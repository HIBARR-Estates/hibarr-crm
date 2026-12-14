import { User } from "..";

export interface PaginatedLeadResponse {
    current_page: number;
    data: Lead[];
    first_page_url: string;
    from: number;
    last_page: number;
    last_page_url: string;
    links: Link[];
    next_page_url: string;
    path: string;
    per_page: number;
    prev_page_url: null;
    to: number;
    total: number;
}

interface Link {
    url: null | string;
    label: string;
    active: boolean;
}

import { LeadLifecycleStatus } from "@/Types/qualification";

import { ILeadFlightItinerary } from './lead-flight-itinerary';

export interface LeadContactMethod {
    id: number;
    type: "email" | "phone";
    identifier: string;
    normalized: string;
    is_main: boolean;
    source_field?: "client_email" | "mobile" | "cell" | "office" | null;
}

export interface Lead {
    id: number;
    lead_flight_itineraries?: ILeadFlightItinerary[];
    contact_methods?: LeadContactMethod[];
    added_by?: User | null;
    lead_owner?: User | null;
    /** Why the viewer sees this row beyond their role: their agent team, a relationship-manager link, or they referred it (crm.record-access-ui). */
    visible_via?: "team" | "rm" | "referral" | null;
    visible_team?: string | null;
    /** Edit / delete the viewer may do on a row they see only through a grant; null = role-based. */
    row_access?: { can_edit: boolean; can_delete: boolean } | null;
    client_id?: number | null;
    salutation?: string | null;
    salutation_value?: string | null;
    gender?: "male" | "female" | null;
    gender_value?: "male" | "female" | null;
    temperature?: "cold" | "warm" | "hot" | null;
    preferred_contact_time?: "morning" | "afternoon" | "evening" | null;
    preferred_contact_times?: ("morning" | "afternoon" | "evening")[] | null;
    category_id?: number | null;
    category_ids?: number[];
    source_id?: number | null;
    client_name?: string;
    client_email?: string;
    client_whatsapp?: string | null;
    client_telegram?: string | null;
    client_instagram?: string | null;
    company_name?: string | null;
    website?: string | null;
    address?: string | null;
    mobile?: string | null;
    cell?: string | null;
    office?: string | null;
    city?: string | null;
    state?: string | null;
    country?: string | null;
    postal_code?: string | null;
    note?: string | null;
    value?: number | null;
    currency_id?: number | null;
    currency?: {
        id?: number;
        currency_code?: string;
        currency_symbol?: string;
        code?: string;
    } | null;
    currency_code?: string | null;
    /** Stored custom avatar filename; when set, image_url points at the upload. */
    image?: string | null;
    image_url?: string;
    client_name_salutation?: string;
    mobile_with_phonecode?: string;
    office_phone_formatted?: string;
    category?: LeadCategory | null;
    categories?: LeadCategory[];
    lead_source?: LeadSource | null;
    leadSource?: LeadSource | null;
    /** Partner/agent who introduced the lead — write-once, see LeadObserver. */
    referred_by_agent_id?: number | null;
    referred_by_agent?: { id: number; user?: User | null } | null;
    client?: User | null;
    created_at?: string;
    updated_at?: string;
    marketing?: LeadMarketing | null;
    lifecycle_status_id?: number | null;
    lead_lifecycle_status_id?: number | null;
    lead_lifecycle_status?: LeadLifecycleStatus | null;
    languages?: string[];
    date_of_birth?: string | null;
    age?: number | null;
    age_range?: string | null;
    nationality?: string | null;
    occupation?: string | null;

    // Custom Fields
    // custom_fields?: Record<string, any>;
    custom_fields_data?: Record<string, any>;

    /** Soonest open task or scheduled meeting; null when the lead has neither. */
    next_action?: LeadNextAction | null;

    /** Current final financial assessment, when the feature is on and the lead has one. */
    financial_summary?: LeadFinancialSummaryRow | null;
}

export interface LeadFinancialSummaryRow {
    /** Reporting currency of the assessment (ISO code). */
    currency: string;
    /** Decimal strings, as the API serialises them. */
    available_now: string;
    available_now_overridden: boolean;
    verified: boolean;
    as_of_date: string;
    refresh_due_on: string | null;
}

export interface LeadNextAction {
    type: "task" | "meeting";
    id: number;
    title: string;
    /** Wall-clock `Y-m-d H:i:s` — parse as local, not UTC. */
    due_at: string;
    /** Meeting type name (e.g. "Video call"); null for tasks. */
    meta?: string | null;
}

/** One time a lead came in through an entry channel (see LeadEntry on the server). */
export interface LeadEntryRow {
    id: number;
    channel_name: string;
    channel_type: string;
    channel_path: string;
    source_entity_type: string | null;
    source_label: string | null;
    is_new_lead: boolean;
    occurred_at: string;
    campaign_label: string | null;
    campaign_key: string | null;
    utm_source: string | null;
    utm_medium: string | null;
    form_key: string | null;
    /** The first-contact clock this entry started, if its channel set a time limit. */
    contact_sla?: {
        status: "awaiting_owner" | "running" | "met";
        first_contact_seconds: number;
        met_in_time: boolean | null;
        breached_at: string | null;
        elapsed_working_seconds: number | null;
        contact_method: "call" | "whatsapp" | "email" | null;
    } | null;
}

export interface LeadUtmTouch {
    id: number;
    lead_id: number;
    utm_source?: string | null;
    utm_medium?: string | null;
    utm_campaign?: string | null;
    utm_content?: string | null;
    utm_term?: string | null;
    utm_audience?: string | null;
    origin?: string | null;
    is_first_touch: boolean;
    created_at: string;
}

export interface LeadMarketing {
    id: number;
    lead_id: number;
    utm_source?: string | null;
    utm_medium?: string | null;
    utm_campaign?: string | null;
    utm_content?: string | null;
    utm_term?: string | null;
    utm_audience?: string | null;
    traffic_source_id?: string | null;
    facebook_click_id?: string | null;
    facebook_lead_id?: string | null;
    facebook_browser_id?: string | null;
    user_agent?: string | null;
    ip_address?: string | null;
    has_registered_for_the_webinar: boolean;
    has_joined_the_facebook_group: boolean;
    has_joined_the_whatsapp_group: boolean;
    has_downloaded_the_ebook: boolean;
    has_attended_the_webinar: boolean;
    registered_for_zoom_meeting: boolean;
    last_webinar_date?: string | null;
    contact_score?: number | null;
    created_at?: string;
    updated_at?: string;
}

export interface LeadCategory {
    id: number;
    category_name: string;
}

export interface LeadSource {
    id: number;
    type: string;
}

// Form data interfaces
export interface CreateLeadFormData {
    salutation?: string;
    gender?: "male" | "female" | null;
    temperature?: "cold" | "warm" | "hot" | null;
    preferred_contact_time?: "morning" | "afternoon" | "evening" | null;
    preferred_contact_times?: ("morning" | "afternoon" | "evening")[] | null;
    client_name: string;
    client_email: string;
    mobile?: string;
    company_name?: string;
    website?: string;
    address?: string;
    cell?: string;
    office?: string;
    city?: string;
    state?: string;
    country?: string;
    postal_code?: string;
    note?: string;
    source_id?: number;
    category_id?: number;
    category_ids?: number[];
    lead_lifecycle_status_id?: number | null;
    lead_owner?: number;
    added_by?: number;
    create_deal?: boolean;
    create_client?: boolean;
    custom_fields_data?: Record<string, any>;
    languages?: string[];
    date_of_birth?: string | null;
    age?: number | null;
    age_range?: string | null;
    nationality?: string | null;
    occupation?: string | null;
    // Deal creation fields
    name?: string; // Deal name
    pipeline?: number;
    stage_id?: number;
    value?: number;
    close_date?: string;
    agent_id?: number;
    product_id?: number[];
    deal_watcher?: number[];
}

// For editing leads
export interface EditLeadFormData extends CreateLeadFormData {
    id: number;
}

// Deprecated interface for backward compatibility
interface Addedby extends User {}

export interface LeadActionResponse {
    status: string;
    message: string;
    redirectUrl?: string;
}
