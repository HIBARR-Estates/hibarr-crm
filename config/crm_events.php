<?php

return [

    /*
    |--------------------------------------------------------------------------
    | CRM Event Record Keeping Engine — Default Configuration
    |--------------------------------------------------------------------------
    |
    | This file defines the default event categories, event types, and business
    | rules that are seeded into the database. These are "system" definitions
    | (is_system = true) and will be upserted on every seed run.
    |
    | Admin-created types (is_system = false) are never overwritten by the seeder.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Event Categories
    |--------------------------------------------------------------------------
    |
    | Top-level groupings for event types.
    |
    */
    'categories' => [
        [
            'slug' => 'deal',
            'name' => 'Deal Events',
            'description' => 'Events related to deal lifecycle and activities.',
        ],
        [
            'slug' => 'lead',
            'name' => 'Lead Events',
            'description' => 'Events related to lead management and conversion.',
        ],
        [
            'slug' => 'property',
            'name' => 'Property Events',
            'description' => 'Events related to property listings and interactions.',
        ],
        [
            'slug' => 'task',
            'name' => 'Task Events',
            'description' => 'Events related to task management.',
        ],
        [
            'slug' => 'contact',
            'name' => 'Contact Events',
            'description' => 'Events related to contacts and client interactions.',
        ],
        [
            'slug' => 'communication',
            'name' => 'Communication Events',
            'description' => 'Events related to communication channels (email, WhatsApp, etc.).',
        ],
        [
            'slug' => 'system',
            'name' => 'System Events',
            'description' => 'System-level events (authentication, configuration, etc.).',
        ],
        [
            'slug' => 'external',
            'name' => 'External Events',
            'description' => 'Events originating from external sources (website visitors, webhooks, etc.).',
        ],
        [
            'slug' => 'user',
            'name' => 'User Events',
            'description' => 'Events related to user actions and profile changes.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Event Types
    |--------------------------------------------------------------------------
    |
    | Specific event types within each category. The 'category' field references
    | the category slug. 'model_type' is the fully qualified model class when
    | applicable. 'sync_processing' controls sync (true) vs async (false).
    | 'business_rule' references a business rule slug when applicable.
    |
    */
    'event_types' => [

        // ── Deal Events ──────────────────────────────────────────
        [
            'slug' => 'deal_created',
            'name' => 'Deal Created',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A new deal has been created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_updated',
            'name' => 'Deal Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal details have been modified.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_value_updated',
            'name' => 'Deal Value Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal monetary value or currency was updated.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_value' => ['type' => 'number', 'label' => 'Old Value'],
                'new_value' => ['type' => 'number', 'label' => 'New Value'],
                'old_currency_id' => ['type' => 'number', 'label' => 'Old Currency ID'],
                'currency_id' => ['type' => 'number', 'label' => 'New Currency ID'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_title_renamed',
            'name' => 'Deal Title Renamed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal title was renamed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_title' => ['type' => 'string', 'label' => 'Old Title'],
                'new_title' => ['type' => 'string', 'label' => 'New Title'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_close_date_changed',
            'name' => 'Deal Close Date Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal close date was changed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_close_date' => ['type' => 'date', 'label' => 'Old Close Date'],
                'new_close_date' => ['type' => 'date', 'label' => 'New Close Date'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_status_changed',
            'name' => 'Deal Status Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal status was changed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_status_id' => ['type' => 'number', 'label' => 'Old Status ID'],
                'status_id' => ['type' => 'number', 'label' => 'New Status ID'],
                'old_status_name' => ['type' => 'string', 'label' => 'Old Status Name'],
                'status_name' => ['type' => 'string', 'label' => 'New Status Name'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_client_changed',
            'name' => 'Deal Client Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Linked client on the deal was changed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_client_id' => ['type' => 'number', 'label' => 'Old Client ID'],
                'client_id' => ['type' => 'number', 'label' => 'New Client ID'],
                'old_client_name' => ['type' => 'string', 'label' => 'Old Client Name'],
                'client_name' => ['type' => 'string', 'label' => 'New Client Name'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_source_changed',
            'name' => 'Deal Source Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal lead source was changed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_source_id' => ['type' => 'number', 'label' => 'Old Source ID'],
                'source_id' => ['type' => 'number', 'label' => 'New Source ID'],
                'old_source_name' => ['type' => 'string', 'label' => 'Old Source Name'],
                'source_name' => ['type' => 'string', 'label' => 'New Source Name'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_outcome_changed',
            'name' => 'Deal Outcome Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal outcome status was changed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'old_outcome_status' => ['type' => 'string', 'label' => 'Old Outcome Status'],
                'outcome_status' => ['type' => 'string', 'label' => 'New Outcome Status'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_stage_changed',
            'name' => 'Deal Stage Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal moved to a different pipeline stage.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_pipeline_changed',
            'name' => 'Deal Pipeline Changed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal moved to a different pipeline.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_agent_assigned',
            'name' => 'Deal Agent Assigned',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'An agent was assigned to a deal.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_note_added',
            'name' => 'Deal Note Added',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A note was added to a deal.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'deal_file_uploaded',
            'name' => 'Deal File Uploaded',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A file was uploaded to a deal.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_property_linked',
            'name' => 'Deal Property Linked',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A property was linked to a deal.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'deal_property_unlinked',
            'name' => 'Deal Property Unlinked',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A property was unlinked from a deal.',
            'sync_processing' => false,
            'metadata_schema' => [
                'old_property_ids' => ['type' => 'array', 'label' => 'Old Property IDs'],
                'new_property_ids' => ['type' => 'array', 'label' => 'New Property IDs'],
                'old_property_names' => ['type' => 'array', 'label' => 'Old Property Names'],
                'new_property_names' => ['type' => 'array', 'label' => 'New Property Names'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_packages_updated',
            'name' => 'Deal Packages Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal packages were attached or removed.',
            'sync_processing' => false,
            'metadata_schema' => [
                'old_package_ids' => ['type' => 'array', 'label' => 'Old Package IDs'],
                'new_package_ids' => ['type' => 'array', 'label' => 'New Package IDs'],
                'old_package_names' => ['type' => 'array', 'label' => 'Old Package Names'],
                'new_package_names' => ['type' => 'array', 'label' => 'New Package Names'],
                'added_package_ids' => ['type' => 'array', 'label' => 'Added Package IDs'],
                'removed_package_ids' => ['type' => 'array', 'label' => 'Removed Package IDs'],
                'added_package_names' => ['type' => 'array', 'label' => 'Added Package Names'],
                'removed_package_names' => ['type' => 'array', 'label' => 'Removed Package Names'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_watchers_updated',
            'name' => 'Deal Watchers Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal watchers were added or removed.',
            'sync_processing' => false,
            'metadata_schema' => [
                'old_watcher_ids' => ['type' => 'array', 'label' => 'Old Watcher IDs'],
                'new_watcher_ids' => ['type' => 'array', 'label' => 'New Watcher IDs'],
                'old_watcher_names' => ['type' => 'array', 'label' => 'Old Watcher Names'],
                'new_watcher_names' => ['type' => 'array', 'label' => 'New Watcher Names'],
                'added_watcher_ids' => ['type' => 'array', 'label' => 'Added Watcher IDs'],
                'removed_watcher_ids' => ['type' => 'array', 'label' => 'Removed Watcher IDs'],
                'added_watcher_names' => ['type' => 'array', 'label' => 'Added Watcher Names'],
                'removed_watcher_names' => ['type' => 'array', 'label' => 'Removed Watcher Names'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_participants_updated',
            'name' => 'Deal Participants Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal participants were added or removed.',
            'sync_processing' => false,
            'metadata_schema' => [
                'old_participant_ids' => ['type' => 'array', 'label' => 'Old Participant IDs'],
                'new_participant_ids' => ['type' => 'array', 'label' => 'New Participant IDs'],
                'old_participant_names' => ['type' => 'array', 'label' => 'Old Participant Names'],
                'new_participant_names' => ['type' => 'array', 'label' => 'New Participant Names'],
                'added_participant_ids' => ['type' => 'array', 'label' => 'Added Participant IDs'],
                'removed_participant_ids' => ['type' => 'array', 'label' => 'Removed Participant IDs'],
                'added_participant_names' => ['type' => 'array', 'label' => 'Added Participant Names'],
                'removed_participant_names' => ['type' => 'array', 'label' => 'Removed Participant Names'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_followup_created',
            'name' => 'Deal Follow-Up Created',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A follow-up or meeting was scheduled for a deal.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'deal_meeting_outcome_logged',
            'name' => 'Deal Meeting Outcome Logged',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'An agent confirmed what happened at a meeting (attended, no-show, rescheduled, cancelled, or partially attended).',
            'sync_processing' => false,
            'metadata_schema' => [
                'followup_id' => ['type' => 'number', 'label' => 'Follow-Up ID'],
                'meeting_type_id' => ['type' => 'number', 'label' => 'Meeting Type ID'],
                'meeting_type_name' => ['type' => 'string', 'label' => 'Meeting Type'],
                'outcome' => ['type' => 'string', 'label' => 'Outcome'],
                'outcome_label' => ['type' => 'string', 'label' => 'Outcome Label'],
                'note_id' => ['type' => 'number', 'label' => 'Note ID'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_task_created',
            'name' => 'Deal Task Created',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A task was created and linked to a deal.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'deal_custom_field_updated',
            'name' => 'Deal Custom Field Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A custom field value on a deal was updated.',
            'sync_processing' => true,
            'metadata_schema' => [
                'custom_field_id' => ['type' => 'number', 'label' => 'Custom Field ID'],
                'field_label' => ['type' => 'string', 'label' => 'Field Label'],
                'field_type' => ['type' => 'string', 'label' => 'Field Type'],
                'old_value' => ['type' => 'string', 'label' => 'Old Value'],
                'new_value' => ['type' => 'string', 'label' => 'New Value'],
                'old_value_display' => ['type' => 'string', 'label' => 'Old Value (display)'],
                'new_value_display' => ['type' => 'string', 'label' => 'New Value (display)'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_hibarr_field_updated',
            'name' => 'Deal Hibarr Field Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'A Hibarr deal field (budget, motivation, documents, etc.) was updated.',
            'sync_processing' => true,
            'metadata_schema' => [
                'field_name' => ['type' => 'string', 'label' => 'Field Name'],
                'field_label' => ['type' => 'string', 'label' => 'Field Label'],
                'field_type' => ['type' => 'string', 'label' => 'Field Type'],
                'old_value' => ['type' => 'string', 'label' => 'Old Value'],
                'new_value' => ['type' => 'string', 'label' => 'New Value'],
                'old_value_display' => ['type' => 'string', 'label' => 'Old Value (display)'],
                'new_value_display' => ['type' => 'string', 'label' => 'New Value (display)'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_analysis_completed',
            'name' => 'Analysis Completed',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal analysis was marked as completed.',
            'sync_processing' => true,
            'metadata_schema' => [
                'completion_type' => ['type' => 'string', 'label' => 'Completion Type'],
                'unfilled_fields' => ['type' => 'number', 'label' => 'Unfilled Fields'],
            ],
        ],
        [
            'slug' => 'deal_lead_marketing_field_updated',
            'name' => 'Deal Lead Marketing Field Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Lead marketing data linked to a deal was updated.',
            'sync_processing' => true,
            'metadata_schema' => [
                'field_name' => ['type' => 'string', 'label' => 'Field Name'],
                'field_label' => ['type' => 'string', 'label' => 'Field Label'],
                'field_type' => ['type' => 'string', 'label' => 'Field Type'],
                'lead_id' => ['type' => 'number', 'label' => 'Lead ID'],
                'old_value' => ['type' => 'string', 'label' => 'Old Value'],
                'new_value' => ['type' => 'string', 'label' => 'New Value'],
                'old_value_display' => ['type' => 'string', 'label' => 'Old Value (display)'],
                'new_value_display' => ['type' => 'string', 'label' => 'New Value (display)'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],
        [
            'slug' => 'deal_lead_updated',
            'name' => 'Deal Lead Updated',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'The lead linked to a deal was updated through the external API.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'channel' => ['type' => 'string', 'label' => 'API Channel'],
                'lead_id' => ['type' => 'number', 'label' => 'Lead ID'],
            ],
        ],
        [
            'slug' => 'deal_closed_won',
            'name' => 'Deal Closed Won',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal was closed as won.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'deal_closed_lost',
            'name' => 'Deal Closed Lost',
            'category' => 'deal',
            'model_type' => 'App\\Models\\Deal',
            'description' => 'Deal was closed as lost.',
            'sync_processing' => true,
        ],

        // ── Lead Events ──────────────────────────────────────────
        [
            'slug' => 'lead_created',
            'name' => 'Lead Created',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A new lead was created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'lead_updated',
            'name' => 'Lead Updated',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead details were updated.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'lead_converted',
            'name' => 'Lead Converted',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead was converted into a deal.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'lead_status_changed',
            'name' => 'Lead Status Changed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead status was changed.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'lead_lifecycle_status_changed',
            'name' => 'Lead Lifecycle Status Changed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead moved between lifecycle statuses (new, contacted, qualified, ...).',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'from_status_id' => ['type' => 'number', 'label' => 'From Status ID'],
                'to_status_id' => ['type' => 'number', 'label' => 'To Status ID'],
                'from_status_key' => ['type' => 'string', 'label' => 'From Status Key'],
                'to_status_key' => ['type' => 'string', 'label' => 'To Status Key'],
            ],
        ],
        [
            'slug' => 'lead_owner_changed',
            'name' => 'Lead Owner Changed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead was reassigned to a different owner.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'from_owner_id' => ['type' => 'number', 'label' => 'From Owner ID'],
                'to_owner_id' => ['type' => 'number', 'label' => 'To Owner ID'],
                'new_owner_name' => ['type' => 'string', 'label' => 'New Owner Name'],
            ],
        ],
        [
            'slug' => 'lead_relationship_manager_added',
            'name' => 'Lead Relationship Manager Added',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A relationship manager was added to a lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'relationship_manager_id' => ['type' => 'number', 'label' => 'Relationship Manager ID'],
                'relationship_manager_name' => ['type' => 'string', 'label' => 'Relationship Manager Name'],
                'actor_id' => ['type' => 'number', 'label' => 'Changed By User ID'],
            ],
        ],
        [
            'slug' => 'lead_relationship_manager_removed',
            'name' => 'Lead Relationship Manager Removed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A relationship manager was removed from a lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'relationship_manager_id' => ['type' => 'number', 'label' => 'Relationship Manager ID'],
                'relationship_manager_name' => ['type' => 'string', 'label' => 'Relationship Manager Name'],
                'actor_id' => ['type' => 'number', 'label' => 'Changed By User ID'],
            ],
        ],
        [
            'slug' => 'lead_note_added',
            'name' => 'Lead Note Added',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A note was added to a lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'note_id' => ['type' => 'number', 'label' => 'Note ID'],
                'note_title' => ['type' => 'string', 'label' => 'Note Title'],
                'note_type' => ['type' => 'string', 'label' => 'Note Visibility'],
            ],
        ],
        [
            'slug' => 'lead_merged',
            'name' => 'Lead Merged',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A duplicate lead was merged into this lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'duplicate_id' => ['type' => 'number', 'label' => 'Merged Duplicate Lead ID'],
                'primary_id' => ['type' => 'number', 'label' => 'Surviving Lead ID'],
            ],
        ],
        // Financial assessment milestones. Timeline rows are visible to everyone who can open the lead,
        // so these carry who/when/which assessment, never an amount, a reason or a figure.
        [
            'slug' => 'financial_assessment_finalised',
            'name' => 'Financial Assessment Finalised',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A financial assessment was finalised on the lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'assessment_id' => ['type' => 'number', 'label' => 'Assessment ID'],
                'as_of_date' => ['type' => 'string', 'label' => 'Assessed As Of'],
                'source' => ['type' => 'string', 'label' => 'Source'],
            ],
        ],
        [
            'slug' => 'financial_assessment_verified',
            'name' => 'Financial Assessment Verified',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'The lead\'s financial assessment was marked as verified.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'assessment_id' => ['type' => 'number', 'label' => 'Assessment ID'],
                'as_of_date' => ['type' => 'string', 'label' => 'Assessed As Of'],
            ],
        ],
        [
            'slug' => 'financial_assessment_override',
            'name' => 'Available Now Overridden',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A person replaced the calculated "available now" figure when finalising a financial assessment.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'assessment_id' => ['type' => 'number', 'label' => 'Assessment ID'],
            ],
        ],
        [
            'slug' => 'lead_first_contact',
            'name' => 'First Contact',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'First outreach / contact was logged for a lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'message' => ['type' => 'string', 'label' => 'Message'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_started',
            'name' => 'Contact Clock Started',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'The time limit to reach a new lead started for its owner.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'owner_id' => ['type' => 'number', 'label' => 'Owner'],
                'due_at' => ['type' => 'string', 'label' => 'Due at'],
                'limit_seconds' => ['type' => 'number', 'label' => 'Limit (seconds)'],
                'recommended_method' => ['type' => 'string', 'label' => 'Recommended method'],
                'after_hours' => ['type' => 'boolean', 'label' => 'Arrived outside working hours'],
                'clock_starts_at' => ['type' => 'string', 'label' => 'Clock starts at'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_paused',
            'name' => 'Contact Clock Paused',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A person stopped the time limit to reach a new lead.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'reason' => ['type' => 'string', 'label' => 'Reason'],
                'remaining_working_seconds' => ['type' => 'number', 'label' => 'Time left (seconds)'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_resumed',
            'name' => 'Contact Clock Resumed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A person restarted a time limit they had stopped.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'due_at' => ['type' => 'string', 'label' => 'Due at'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_met',
            'name' => 'Contacted In Time',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A new lead was contacted within the time limit of its channel.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'method' => ['type' => 'string', 'label' => 'Method'],
                'recommended_method' => ['type' => 'string', 'label' => 'Recommended method'],
                'limit_seconds' => ['type' => 'number', 'label' => 'Limit (seconds)'],
                'elapsed_working_seconds' => ['type' => 'number', 'label' => 'Time taken (seconds)'],
                'contacted_by_owner' => ['type' => 'boolean', 'label' => 'Contacted by the owner'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_missed',
            'name' => 'Contacted Late',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'A new lead was contacted, but after the time limit of its channel.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'method' => ['type' => 'string', 'label' => 'Method'],
                'recommended_method' => ['type' => 'string', 'label' => 'Recommended method'],
                'limit_seconds' => ['type' => 'number', 'label' => 'Limit (seconds)'],
                'elapsed_working_seconds' => ['type' => 'number', 'label' => 'Time taken (seconds)'],
                'contacted_by_owner' => ['type' => 'boolean', 'label' => 'Contacted by the owner'],
            ],
        ],
        [
            'slug' => 'lead_contact_sla_breached',
            'name' => 'Contact Time Limit Passed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'The time limit to reach a new lead passed with no contact.',
            'sync_processing' => true,
            'metadata_schema' => [
                'comment' => ['type' => 'string', 'label' => 'Description'],
                'owner_id' => ['type' => 'number', 'label' => 'Owner'],
                'limit_seconds' => ['type' => 'number', 'label' => 'Limit (seconds)'],
                'recommended_method' => ['type' => 'string', 'label' => 'Recommended method'],
            ],
        ],
        [
            'slug' => 'qualification_completed',
            'name' => 'Qualification Completed',
            'category' => 'lead',
            'model_type' => 'App\\Models\\Lead',
            'description' => 'Lead qualification was completed with an outcome.',
            'sync_processing' => true,
            'metadata_schema' => [
                'qualification_id' => ['type' => 'number', 'label' => 'Qualification ID'],
                'template_id' => ['type' => 'string', 'label' => 'Template ID'],
                'template_version' => ['type' => 'number', 'label' => 'Template Version'],
                'outcome' => ['type' => 'string', 'label' => 'Winning Outcome'],
                'outcomes' => ['type' => 'array', 'label' => 'Selected Outcomes'],
                'winning_outcome' => ['type' => 'string', 'label' => 'Winning Outcome'],
                'lifecycle_status_key' => ['type' => 'string', 'label' => 'Lifecycle Status Key'],
                'outcome_comment' => ['type' => 'string', 'label' => 'Agent Outcome Comment'],
                'comment' => ['type' => 'string', 'label' => 'Description'],
            ],
        ],

        // ── Property Events ──────────────────────────────────────
        [
            'slug' => 'property_created',
            'name' => 'Property Created',
            'category' => 'property',
            'model_type' => 'App\\Models\\Property',
            'description' => 'A new property listing was created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'property_updated',
            'name' => 'Property Updated',
            'category' => 'property',
            'model_type' => 'App\\Models\\Property',
            'description' => 'Property details were updated.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'property_viewed',
            'name' => 'Property Viewed',
            'category' => 'property',
            'model_type' => 'App\\Models\\Property',
            'description' => 'A property was viewed (e.g. by a website visitor).',
            'sync_processing' => false,
            'business_rule' => 'site_visitor_property_view',
        ],
        [
            'slug' => 'property_enquiry_received',
            'name' => 'Property Enquiry Received',
            'category' => 'property',
            'model_type' => 'App\\Models\\Property',
            'description' => 'An enquiry was received for a property.',
            'sync_processing' => false,
            'business_rule' => 'site_visitor_property_enquiry',
        ],

        // ── Task Events ──────────────────────────────────────────
        [
            'slug' => 'task_created',
            'name' => 'Task Created',
            'category' => 'task',
            'model_type' => 'App\\Models\\Task',
            'description' => 'A new task was created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'task_completed',
            'name' => 'Task Completed',
            'category' => 'task',
            'model_type' => 'App\\Models\\Task',
            'description' => 'A task was marked as completed.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'task_updated',
            'name' => 'Task Updated',
            'category' => 'task',
            'model_type' => 'App\\Models\\Task',
            'description' => 'Task details were updated.',
            'sync_processing' => true,
        ],

        // ── Contact Events ───────────────────────────────────────
        [
            'slug' => 'contact_created',
            'name' => 'Contact Created',
            'category' => 'contact',
            'model_type' => 'App\\Models\\LeadContact',
            'description' => 'A new contact was created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'contact_updated',
            'name' => 'Contact Updated',
            'category' => 'contact',
            'model_type' => 'App\\Models\\LeadContact',
            'description' => 'Contact details were updated.',
            'sync_processing' => true,
        ],

        // ── Communication Events ─────────────────────────────────
        [
            'slug' => 'email_sent',
            'name' => 'Email Sent',
            'category' => 'communication',
            'description' => 'An email was sent from the CRM.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'email_received',
            'name' => 'Email Received',
            'category' => 'communication',
            'description' => 'An email was received and logged.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'whatsapp_message_sent',
            'name' => 'WhatsApp Message Sent',
            'category' => 'communication',
            'description' => 'A WhatsApp message was sent.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'whatsapp_message_received',
            'name' => 'WhatsApp Message Received',
            'category' => 'communication',
            'description' => 'A WhatsApp message was received.',
            'sync_processing' => false,
        ],
        //Call Bridge events
        [
            'slug' => 'call_started',
            'name' => 'Call Started',
            'category' => 'communication',
            'description' => 'A call was initiated via the call bridge.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
                'task_id' => ['type' => 'number', 'label' => 'Task ID'],
            ],
        ],
        [
            'slug' => 'call_ended',
            'name' => 'Call Ended',
            'category' => 'communication',
            'description' => 'A call was ended via the call bridge.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'duration' => ['type' => 'number', 'label' => 'Duration (seconds)'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
                'task_id' => ['type' => 'number', 'label' => 'Task ID'],
            ],
        ],
        [
            'slug' => 'call_missed',
            'name' => 'Call Missed',
            'category' => 'communication',
            'description' => 'A call was missed (inbound, not answered).',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
            ],
        ],
        [
            'slug' => 'call_declined',
            'name' => 'Call Declined',
            'category' => 'communication',
            'description' => 'A call was declined or rejected by the callee.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
            ],
        ],
        [
            'slug' => 'call_voicemail',
            'name' => 'Call Voicemail',
            'category' => 'communication',
            'description' => 'A call was routed to voicemail.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'duration' => ['type' => 'number', 'label' => 'Duration (seconds)'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
            ],
        ],
        [
            'slug' => 'call_busy',
            'name' => 'Call Busy',
            'category' => 'communication',
            'description' => 'A call could not be completed because the line was busy.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
            ],
        ],
        [
            'slug' => 'call_failed',
            'name' => 'Call Failed',
            'category' => 'communication',
            'description' => 'A call failed to connect or was cancelled before connecting.',
            'sync_processing' => true,
            'metadata_schema' => [
                'call_id' => ['type' => 'string', 'label' => 'Call ID'],
                'phone_number' => ['type' => 'string', 'label' => 'Phone Number'],
                'direction' => ['type' => 'string', 'label' => 'Direction'],
            ],
        ],

        // ── System Events ────────────────────────────────────────
        [
            'slug' => 'user_login',
            'name' => 'User Login',
            'category' => 'system',
            'description' => 'A person authenticated: single sign-on, a password, a verification code, or a new account. A remembered browser and impersonation are not sign-ins.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'user_logout',
            'name' => 'User Logout',
            'category' => 'system',
            'description' => 'A person ended their session, single sign-on ended it, or the account can no longer sign in. Stopping impersonation is not a sign-out.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'settings_changed',
            'name' => 'Settings Changed',
            'category' => 'system',
            'description' => 'System settings were modified.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'data_import',
            'name' => 'Data Import',
            'category' => 'system',
            'description' => 'A data import operation was performed.',
            'sync_processing' => false,
        ],
        [
            'slug' => 'data_export',
            'name' => 'Data Export',
            'category' => 'system',
            'description' => 'A data export operation was performed.',
            'sync_processing' => false,
        ],

        // ── External Events ──────────────────────────────────────
        [
            'slug' => 'website_visit',
            'name' => 'Website Visit',
            'category' => 'external',
            'description' => 'A visitor accessed the website.',
            'sync_processing' => false,
            'business_rule' => 'site_visitor_tracking',
        ],
        [
            'slug' => 'form_submission',
            'name' => 'Form Submission',
            'category' => 'external',
            'description' => 'A form was submitted from an external source.',
            'sync_processing' => false,
            'business_rule' => 'external_form_submission',
        ],
        [
            'slug' => 'webhook_received',
            'name' => 'Webhook Received',
            'category' => 'external',
            'description' => 'A webhook payload was received from an external service.',
            'sync_processing' => false,
        ],

        // ── User Events ──────────────────────────────────────────
        [
            'slug' => 'user_created',
            'name' => 'User Created',
            'category' => 'user',
            'model_type' => 'App\\Models\\User',
            'description' => 'A new user account was created.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'user_updated',
            'name' => 'User Updated',
            'category' => 'user',
            'model_type' => 'App\\Models\\User',
            'description' => 'User profile was updated.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'user_deactivated',
            'name' => 'User Deactivated',
            'category' => 'user',
            'model_type' => 'App\\Models\\User',
            'description' => 'A user account was deactivated.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'impersonation_started',
            'name' => 'Impersonation started',
            'category' => 'user',
            'model_type' => 'App\\Models\\User',
            'description' => 'An administrator started acting on behalf of an employee.',
            'sync_processing' => true,
        ],
        [
            'slug' => 'impersonation_ended',
            'name' => 'Impersonation ended',
            'category' => 'user',
            'model_type' => 'App\\Models\\User',
            'description' => 'An administrator stopped acting on behalf of an employee.',
            'sync_processing' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Business Rules
    |--------------------------------------------------------------------------
    |
    | Named business rules that event types can reference. External consumers
    | can send a business_rule_slug to tie an event to a specific business rule.
    | The rule_config JSON is extensible for future rule evaluation.
    |
    */
    'business_rules' => [
        [
            'slug' => 'site_visitor_property_view',
            'name' => 'Site Visitor Property View',
            'description' => 'Triggered when a website visitor views a property listing.',
            'rule_config' => [
                'source' => 'website',
                'action' => 'property_view',
            ],
        ],
        [
            'slug' => 'site_visitor_property_enquiry',
            'name' => 'Site Visitor Property Enquiry',
            'description' => 'Triggered when a website visitor submits a property enquiry.',
            'rule_config' => [
                'source' => 'website',
                'action' => 'property_enquiry',
            ],
        ],
        [
            'slug' => 'site_visitor_tracking',
            'name' => 'Site Visitor Tracking',
            'description' => 'General tracking of website visitor activity.',
            'rule_config' => [
                'source' => 'website',
                'action' => 'page_view',
            ],
        ],
        [
            'slug' => 'external_form_submission',
            'name' => 'External Form Submission',
            'description' => 'Processing of form submissions from external sources.',
            'rule_config' => [
                'source' => 'external',
                'action' => 'form_submit',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Retention Policy
    |--------------------------------------------------------------------------
    |
    | Default retention settings applied when a company does not have a
    | specific retention policy configured.
    |
    */
    'retention' => [
        'max_age_days' => 365,
        'max_row_count' => 5000000,
        'archive_storage' => 'database',
        'archive_table' => 'crm_events_archive',
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Settings
    |--------------------------------------------------------------------------
    |
    | Cache TTL for event type lookups (in seconds).
    |
    */
    'cache' => [
        'event_type_ttl' => 300, // 5 minutes
        'prefix' => 'crm_event_',
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Settings
    |--------------------------------------------------------------------------
    |
    | Queue name and connection for async event processing.
    |
    */
    'queue' => [
        'connection' => null, // null = default connection
        // 'name' => 'crm_events',
        'name' => 'default', // made default queue name to crm_events to avoid changing supervisor config in production. Can be overridden in .env if needed.
    ],

    /*
    |--------------------------------------------------------------------------
    | OL Outbound Webhook Sync
    |--------------------------------------------------------------------------
    |
    | CRM to OL one-way event sync settings. These slugs are allowed to fan out
    | to the OL webhook pipeline when the feature flag is enabled.
    |
    */
    'ol_webhook' => [
        'event_slugs' => [
            'lead_created',
            'lead_updated',
            'deal_created',
            'deal_updated',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | First Contact Detection
    |--------------------------------------------------------------------------
    |
    | The CRM cannot observe outbound messages directly (communication_activities
    | carries no direction, and no inbound email/WhatsApp ingestion exists yet).
    | Until it can, "first contact" is proxied by the first agent-originated
    | activity recorded against a lead. Recording any of these slugs stamps
    | leads.first_contacted_at — see CrmEventService::stampLeadFirstContact().
    |
    | Slugs are matched by name, so custom per-company types (e.g. 'phone_call')
    | can be added here without a code change. When real comms ingestion lands,
    | add its slugs here and the metric sharpens with no schema change.
    |
    */
    'first_contact' => [
        'slugs' => [
            'lead_note_added',
            'deal_note_added',
            'deal_followup_created',
            'qualification_completed',
            'phone_call',
            'call_started',
        ],
        // These slugs still stamp leads.first_contacted_at, but do NOT emit a
        // separate lead_first_contact timeline milestone — the note/follow-up
        // event itself already represents the contact on the timeline, so the
        // extra "First contact logged" row is redundant noise.
        'skip_event_slugs' => [
            'lead_note_added',
            'deal_note_added',
        ],
    ],

];
