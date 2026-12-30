import type { Lead } from "@/Types/api/leads";
import { useTd } from "@/Hooks/useDynamicTranslation";
import Icon from "@/Components/Redesign/primitives/Icon";
import type { DossierSectionDef } from "../../config/dossierSections";
import {
    getDossierFieldValue,
    isMeaningfulDossierValue,
} from "../../adapters/dossierAdapter";

interface EngagementChecklistProps {
    lead: Lead;
    section: DossierSectionDef;
}

/**
 * Marketing engagement in the dossier: the contact score as a headline, then
 * each yes/no signal as a ticked (done) or empty (not yet) item, so the rail
 * reads at a glance instead of as a column of "Yes" / "No".
 */
export default function EngagementChecklist({
    lead,
    section,
}: EngagementChecklistProps) {
    const { td } = useTd();
    const score = section.scoreField
        ? getDossierFieldValue(lead, section.scoreField.key)
        : "";
    const hasScore = isMeaningfulDossierValue(score);

    return (
        <div className="v2-dossier-engagement">
            {section.scoreField && (
                <div className="v2-dossier-engagement__score">
                    <b className={hasScore ? undefined : "is-empty"}>
                        {hasScore ? score : "—"}
                    </b>
                    <span>{td(section.scoreField.label, { source: "en" })}</span>
                </div>
            )}
            <ul className="v2-dossier-engagement__list">
                {section.fields.map((field) => {
                    // The adapter normalises yes/no flags to "Yes" / "No" / "".
                    const done = getDossierFieldValue(lead, field.key) === "Yes";
                    const meta = field.metaKey
                        ? getDossierFieldValue(lead, field.metaKey)
                        : "";

                    return (
                        <li
                            key={field.key}
                            className={`v2-dossier-engagement__item${
                                done ? " is-done" : ""
                            }`}
                        >
                            <span
                                className="v2-dossier-engagement__mark"
                                aria-hidden="true"
                            >
                                {done && <Icon name="check" size={10} />}
                            </span>
                            <span className="v2-dossier-engagement__label">
                                {td(field.label, { source: "en" })}
                                <span className="sr-only">
                                    {": "}
                                    {done
                                        ? td("Yes", { source: "en" })
                                        : td("No", { source: "en" })}
                                </span>
                            </span>
                            {done && isMeaningfulDossierValue(meta) && (
                                <span className="v2-dossier-engagement__meta">
                                    {meta}
                                </span>
                            )}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
