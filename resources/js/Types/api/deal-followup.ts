import { User } from "..";
import { Deal } from "./deals";
import { Lead } from "./leads";
import type { MeetingAttendanceOutcome } from "./meeting-attendance-confirmation";

export interface Reminder {
    time: number;
    type: "minute" | "hour" | "day";
    is_default?: boolean;
}

export interface MeetingSummary {
    id: number;
    /** Null for a meeting booked against a lead alone. */
    deal_id: number | null;
    meeting_type_id?: number | null;
    summary_object: Record<string, string>;
    created_at: string;
    updated_at: string;
    /** "ai" until a person writes or corrects it. */
    source?: "ai" | "manual";
    /**
     * The latest automatic summary that arrived while a person's own version
     * was in place — kept beside it, offered rather than applied.
     */
    ai_summary_object?: Record<string, unknown> | null;
    edited_at?: string | null;
    editor?: { id: number; name: string } | null;
}

export interface DealFollowup {
    id: number;
    lead_id?: number | null;
    deal_id?: number | null;
    /** Public uuid of the email message this meeting was created from, if any. */
    source_email_message_id?: string | null;
    next_follow_up_date: string;
    duration?: number | null; // Meeting duration in minutes
    meeting_link: string;
    /** "zoom" when OL made the meeting's Zoom link. */
    meeting_provider?: string | null;
    status: string;
    location: string;
    created_at: string;
    updated_at: string;
    summary_id?: number;
    added_by?: User;
    /** User "in charge of" the meeting. Immutable once the meeting is saved. */
    host_id?: number | null;
    host?: { id: number; name: string; image?: string | null } | null;
    /** IANA zone the meeting was booked in; next_follow_up_date stays UTC. */
    timezone?: string | null;
    meeting_type?: {
        id: number;
        name: string;
        color?: string;
    };
    remark?: string;
    reminders?: Reminder[];
    participants?: number[]; // Array of user IDs
    meeting_summary?: MeetingSummary;
    /** When the CRM last asked the automation for this meeting's summary again. */
    summary_retry_requested_at?: string | null;
    summary_retry_count?: number;
    deal?:
        | (Pick<Deal, "id" | "name"> & {
              leadStage?: {
                  id: number;
                  name: string;
                  slug?: string;
                  label_color?: string | null;
              } | null;
              contact?: {
                  id: number;
                  client_name: string;
                  mobile?: string | null;
                  cell?: string | null;
                  office?: string | null;
                  mobile_with_phonecode?: string | null;
                  office_phone_formatted?: string | null;
              } | null;
          })
        | Deal;
    zoho_calendar_job_id?: string | null;
    zoho_calendar_sync_status?: "pending" | "synced" | "failed" | null;
    zoho_calendar_event_uid?: string | null;
    /** OL's reason for the last failed sync; null once synced. */
    zoho_calendar_sync_error?: string | null;
    /** Tri-state: null = not yet confirmed, true/false = manually confirmed after the meeting. */
    client_attended?: boolean | null;
    /** Set once, via the attendance-confirmation flow — null while still pending. */
    attendance_outcome?: MeetingAttendanceOutcome | null;
    attendance_outcome_logged_at?: string | null;
    attendance_outcome_logged_by?: number | null;
    /** Who recorded (or last changed) the outcome — eager-loaded as `outcomeLoggedBy`. */
    outcome_logged_by?: { id: number; name: string; image?: string | null } | null;
    lead?: Pick<
        Lead,
        | "id"
        | "client_name"
        | "client_name_salutation"
        | "client_email"
        | "company_name"
        | "mobile"
        | "cell"
        | "office"
        | "mobile_with_phonecode"
        | "office_phone_formatted"
    >;
    effective_duration?: number; // Computed: duration ?? 30
    participant_users?: {
        id: number;
        name: string;
        image?: string;
        email?: string;
        image_url?: string;
    }[]; // Resolved from participants IDs
}

/** Paginated response shape for meetings (Laravel paginator) */
export interface PaginatedFollowupResponse {
    current_page: number;
    data: DealFollowup[];
    first_page_url: string;
    from: number;
    last_page: number;
    last_page_url: string;
    next_page_url: string | null;
    path: string;
    per_page: number;
    prev_page_url: string | null;
    to: number;
    total: number;
}
