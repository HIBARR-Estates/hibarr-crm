import { useCallback, useMemo, useState } from "react";
import type { Lead } from "@/Types/api/leads";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useUserDateTime } from "@/Hooks/useUserDateTime";
import { DOSSIER_SECTIONS } from "../../config/dossierSections";
import type { DossierFieldKey } from "../../config/dossierSections";
import {
    countFilledFields,
    getDossierFieldValue,
    isMeaningfulDossierValue,
} from "../../adapters/dossierAdapter";
import ClickToCallButton from "@/Components/ClickToCallButton";
import useLeadInfoFieldUpdate from "../../hooks/useLeadInfoFieldUpdate";
import {
    LeadCategoryField,
    LeadPreferredContactTimeField,
    LeadSourceField,
    LeadTemperatureField,
} from "../lead-info/LeadAttributionFields";
import DossierField from "./DossierField";
import DossierSection from "./DossierSection";
import EngagementChecklist from "./EngagementChecklist";

/** Dossier keys that edit in place instead of rendering a read-only value. */
const EDITABLE_FIELDS: Partial<
    Record<DossierFieldKey, typeof LeadSourceField>
> = {
    source: LeadSourceField,
    category: LeadCategoryField,
    temperature: LeadTemperatureField,
    preferredContactTime: LeadPreferredContactTimeField,
};

interface LeadDossierProps {
    lead: Lead;
    onOpenLeadInfo?: () => void;
    /** Record-scoped edit permission, from the parent's `canEditLead` check. */
    canEdit?: boolean;
}

export default function LeadDossier({
    lead,
    onOpenLeadInfo,
    canEdit = false,
}: LeadDossierProps) {
    const { td } = useTd();
    const { formatDateTime } = useUserDateTime();
    const { isFieldLoading, handleFieldUpdate } =
        useLeadInfoFieldUpdate(canEdit);
    // Exclusive accordion: opening one section closes the other. Clicking the
    // open section collapses it, leaving none open.
    const [openSectionId, setOpenSectionId] = useState<string | null>(
        () => DOSSIER_SECTIONS.find((section) => section.defaultOpen)?.id ?? null,
    );

    const toggleSection = useCallback((sectionId: string) => {
        setOpenSectionId((prev) => (prev === sectionId ? null : sectionId));
    }, []);

    const sectionCounts = useMemo(
        () =>
            DOSSIER_SECTIONS.map((section) =>
                section.layout === "checklist"
                    ? {
                          // Checklist header counts signals done, not fields filled.
                          id: section.id,
                          filled: section.fields.filter(
                              (field) =>
                                  getDossierFieldValue(lead, field.key) ===
                                  "Yes",
                          ).length,
                          total: section.fields.length,
                      }
                    : {
                          id: section.id,
                          ...countFilledFields(
                              lead,
                              section.fields.map((field) => field.key),
                          ),
                      },
            ),
        [lead],
    );

    const createdLabel = lead.created_at
        ? formatDateTime(lead.created_at)
        : null;
    const updatedLabel = lead.updated_at
        ? formatDateTime(lead.updated_at)
        : null;

    return (
        <aside
            className="v2-dossier"
            data-tour="lead-dossier"
            style={{
                padding: "14px 16px",
            }}
        >
            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "space-between",
                    marginBottom: 4,
                }}
            >
                <h2 style={{ fontSize: 15, fontWeight: 700, margin: 0 }}>
                    {td("Dossier", { source: "en" })}
                </h2>
                {onOpenLeadInfo && (
                    <button
                        type="button"
                        onClick={onOpenLeadInfo}
                        style={{
                            background: "none",
                            border: "none",
                            color: "var(--dr-blue)",
                            fontSize: 12,
                            fontWeight: 600,
                            cursor: "pointer",
                            fontFamily: "inherit",
                        }}
                    >
                        {td("Edit in Lead info", { source: "en" })}
                    </button>
                )}
            </div>

            {DOSSIER_SECTIONS.map((section, index) => {
                const counts = sectionCounts.find((item) => item.id === section.id);
                const isOpen = openSectionId === section.id;

                return (
                    <DossierSection
                        key={section.id}
                        title={section.title}
                        filled={counts?.filled ?? 0}
                        total={counts?.total ?? section.fields.length}
                        open={isOpen}
                        onToggle={() => toggleSection(section.id)}
                        isLast={index === DOSSIER_SECTIONS.length - 1}
                    >
                        {section.layout === "checklist" ? (
                            <EngagementChecklist lead={lead} section={section} />
                        ) : section.fields.map((field) => {
                            const displayValue = getDossierFieldValue(
                                lead,
                                field.key,
                            );
                            const EditableField = EDITABLE_FIELDS[field.key];

                            return (
                                // `group` is what reveals the inline-edit pencil (and the
                                // dashed underline) on the hovered row — the shared
                                // EditableField renders it as `hidden group-hover:inline-flex`,
                                // so without this marker class it never appears at all.
                                <div
                                    key={field.key}
                                    className="v2-dossier-row group"
                                >
                                    <span style={{ color: "var(--dr-text)" }}>
                                        {td(field.label, { source: "en" })}
                                    </span>
                                    {EditableField ? (
                                        <EditableField
                                            lead={lead}
                                            onFieldUpdate={handleFieldUpdate}
                                            isFieldLoading={isFieldLoading}
                                            disabled={!canEdit}
                                        />
                                    ) : (
                                        <span className="inline-flex items-center gap-1.5 min-w-0">
                                            <DossierField
                                                value={displayValue}
                                                placeholder={
                                                    field.placeholder || "Not set"
                                                }
                                                tone={field.tone}
                                                copyable={
                                                    field.copyable !== false &&
                                                    section.copyable !== false
                                                }
                                            />
                                            {field.key === "mobile" &&
                                                isMeaningfulDossierValue(
                                                    displayValue,
                                                ) && (
                                                    <ClickToCallButton
                                                        phone={displayValue}
                                                        entity={{
                                                            type: "lead",
                                                            id: lead.id,
                                                        }}
                                                        className="mt-0"
                                                    />
                                                )}
                                        </span>
                                    )}
                                </div>
                            );
                        })}
                    </DossierSection>
                );
            })}

            {(createdLabel || updatedLabel) && (
                <footer className="v2-dossier-footnote">
                    {createdLabel ? (
                        <div>
                            {td("Created", { source: "en" })} {createdLabel}
                        </div>
                    ) : null}
                    {updatedLabel ? (
                        <div>
                            {td("Updated", { source: "en" })} {updatedLabel}
                        </div>
                    ) : null}
                </footer>
            )}
        </aside>
    );
}
