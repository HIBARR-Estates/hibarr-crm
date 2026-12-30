import type { DossierSectionId } from "../types";

/** High-signal glance keys shown in the dossier rail. */
export type DossierFieldKey =
    | "mobile"
    | "email"
    | "source"
    | "category"
    | "temperature"
    | "preferredContactTime"
    | "leadValue"
    | "contactScore"
    | "hasAttendedWebinar"
    | "lastWebinarDate"
    | "hasDownloadedEbook"
    | "hasJoinedFbGroup"
    | "hasJoinedWhatsappGroup"
    | "hasRegisteredWebinar";

export interface DossierFieldDef {
    key: DossierFieldKey;
    label: string;
    mutedEmpty?: boolean;
    tone?: "green";
    placeholder?: string;
    /** Override section-level copyable for this field. */
    copyable?: boolean;
    /** Checklist layout only: secondary value shown at the end of the line. */
    metaKey?: DossierFieldKey;
}

export interface DossierSectionDef {
    id: DossierSectionId;
    title: string;
    /**
     * Open on first paint. Sections are an exclusive accordion (one open at a
     * time), so only the first section with this flag starts open.
     */
    defaultOpen?: boolean;
    /** When false, values are display-only (no click-to-copy). */
    copyable?: boolean;
    /**
     * `rows` (default): label / value grid.
     * `checklist`: a headline score field, then yes/no signals as ticked or
     * empty items (see EngagementChecklist).
     */
    layout?: "rows" | "checklist";
    /** Checklist layout only: the headline number shown above the items. */
    scoreField?: DossierFieldDef;
    fields: DossierFieldDef[];
}

/**
 * Dossier is a read-only snapshot of the most important lead signals.
 * Editable profile fields live under Lead info. Sections open one at a time;
 * "Registered for Zoom" is intentionally not shown here or anywhere else.
 */
export const DOSSIER_SECTIONS: DossierSectionDef[] = [
    {
        id: "overview",
        title: "Overview",
        defaultOpen: true,
        fields: [
            { key: "mobile", label: "Phone" },
            { key: "email", label: "Email" },
            { key: "source", label: "Source", copyable: false },
            { key: "category", label: "Category", copyable: false },
            { key: "temperature", label: "Temperature", copyable: false },
            {
                key: "preferredContactTime",
                label: "Preferred contact time",
                copyable: false,
            },
        ],
    },
    {
        id: "engagement",
        title: "Marketing engagement",
        copyable: false,
        layout: "checklist",
        scoreField: { key: "contactScore", label: "contact score" },
        fields: [
            { key: "hasRegisteredWebinar", label: "Registered for webinar" },
            {
                key: "hasAttendedWebinar",
                label: "Attended webinar",
                metaKey: "lastWebinarDate",
            },
            { key: "hasDownloadedEbook", label: "Downloaded ebook" },
            { key: "hasJoinedWhatsappGroup", label: "Joined WhatsApp group" },
            { key: "hasJoinedFbGroup", label: "Joined Facebook group" },
        ],
    },
];
