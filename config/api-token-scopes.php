<?php

return [
    /*
    |--------------------------------------------------------------------------
    | API token endpoint scopes
    |--------------------------------------------------------------------------
    |
    | Scope keys match Laravel route names. Tokens with null/empty scopes have
    | full access (backward compatible). Restricted tokens must include the
    | route name for each endpoint they call.
    |
    */
    'groups' => [
        'crm_write' => [
            'label' => 'CRM Write (API v2)',
            'scopes' => [
                'api.v2.tasks.index' => 'List tasks',
                'api.v2.tasks.create' => 'Create tasks',
                'api.v2.tasks.show' => 'Read task',
                'api.v2.tasks.update' => 'Update task',
                'api.v2.tasks.destroy' => 'Delete task',
                'api.v2.notes.index' => 'List notes',
                'api.v2.notes.create' => 'Create notes',
                'api.v2.notes.show' => 'Read note',
                'api.v2.notes.update' => 'Update note',
                'api.v2.notes.destroy' => 'Delete note',
                'api.v2.meetings.index' => 'List meetings',
                'api.v2.meetings.create' => 'Create meetings',
                'api.v2.meetings.show' => 'Read meeting',
                'api.v2.meetings.update' => 'Update meeting',
                'api.v2.meetings.destroy' => 'Delete meeting',
                'api.v2.payments.index' => 'List payments',
                'api.v2.payments.upsert' => 'Create or update payments',
                'api.v2.payments.show' => 'Read payment',
                'api.v2.sally-meetings.index' => 'List Sally meeting insights',
                'api.v2.sally-meetings.show' => 'Read Sally meeting insight',
                'api.v2.sally-meetings.upsert' => 'Create or update Sally meeting insights',
            ],
        ],
        'employees' => [
            'label' => 'Employees (API v2)',
            'scopes' => [
                'api.v2.employees.create.compat' => 'Create employee',
                'api.v2.employees.findOrCreate.compat' => 'Find or create employee',
                'api.v2.employees.list.compat' => 'List employees',
                'api.v2.employees.departments.compat' => 'List departments',
                'api.v2.employees.designations.compat' => 'List designations',
                'api.v2.employees.get.compat' => 'Read employee',
                'api.v2.employees.update.compat' => 'Update employee',
            ],
        ],
        'leads_deals' => [
            'label' => 'Leads & Deals',
            'scopes' => [
                'api.leads.index' => 'List leads',
                'api.deals.create' => 'Create deal',
                'api.contacts.createOrUpdate' => 'Create or update contact',
                'api.contacts.entry' => 'File a lead entry for an existing contact',
                'api.qualification-actions.index' => 'List qualification action catalog',
                'api.lead-fields.index' => 'List lead fields (field catalog)',
            ],
        ],
        'financial_assessments' => [
            'label' => 'Financial assessments',
            'scopes' => [
                'api.leads.financial-assessments.index' => 'List a lead\'s finalised financial assessments',
                'api.leads.financial-assessments.current' => 'Read a lead\'s current financial assessment',
                'api.leads.financial-assessments.show' => 'Read one financial assessment',
            ],
        ],
        'custom_fields' => [
            'label' => 'Custom Fields',
            'scopes' => [
                'api.custom-fields.index' => 'List custom field definitions',
            ],
        ],
        'communication' => [
            'label' => 'Communication',
            'scopes' => [
                'api.communication-activities.store' => 'Create communication activity',
                'api.deals.communication-activities' => 'List deal communication activities',
                'api.leads.communication-activities' => 'List lead communication activities',
                'api.communication-activities.by-channel' => 'List activities by channel',
                'api.communication-activities.send-email' => 'Send communication email',
                'api.meeting-summary' => 'Meeting summary (legacy POST)',
                'api.meeting-summary.show' => 'Read meeting summary',
                'api.meeting-summary.store' => 'Create meeting summary',
            ],
        ],
        'tasks' => [
            'label' => 'Tasks (read-only)',
            'scopes' => [
                'api.tasks.today' => 'List tasks due today',
            ],
        ],
        'properties' => [
            'label' => 'Properties',
            'scopes' => [
                'api.properties.index' => 'List properties',
                'api.properties.show' => 'Read property',
                'api.properties.expose' => 'Read property expose presentation data',
                'api.properties.filters.property_types' => 'Property type filters',
                'api.properties.filters.features' => 'Property feature filters',
                'api.properties.filters.location' => 'Property location filters',
            ],
        ],
        'developer_projects' => [
            'label' => 'Developer Projects',
            'scopes' => [
                'api.developer-projects.index' => 'List developer projects',
                'api.developer-projects.show' => 'Read developer project',
                'api.developer-projects.expose' => 'Read developer project expose presentation data',
                'api.developer-projects.unit-types.expose' => 'Read unit type expose presentation data',
            ],
        ],
        'expose_snapshots' => [
            'label' => 'Expose Snapshots',
            'scopes' => [
                'api.expose-snapshots.create' => 'Mint expose snapshot reference',
                'api.expose-snapshots.show' => 'Read expose snapshot by reference token',
                'api.expose-snapshots.index' => 'List expose snapshots',
            ],
        ],
        'external_events' => [
            'label' => 'External Events',
            'scopes' => [
                'api.external-events.store' => 'Create external event',
                'api.external-events.index' => 'List external events',
                'api.external-events.show' => 'Read external event',
            ],
        ],
        'bitrix' => [
            'label' => 'Bitrix Import',
            'scopes' => [
                'api.bitrix.import' => 'Import deals',
                'api.bitrix.contact.import' => 'Import contacts',
                'api.bitrix.comments.import' => 'Import comments',
                'api.bitrix.tasks.import' => 'Import tasks',
            ],
        ],
        'internal' => [
            'label' => 'Internal / MLM',
            'scopes' => [
                'api.internal.agents.commission-profile.show' => 'Read agent commission profile',
                'api.internal.agents.commission-profile.update' => 'Update agent commission profile',
                'api.internal.commissions.levels.index' => 'List commission levels',
                'api.internal.agents.level.update' => 'Update agent level',
                'api.internal.wrapped.company.show' => 'Read the company\'s yearly Wrapped totals',
                'api.internal.wrapped.people.show' => 'Read each user\'s own yearly Wrapped counts',
                'api.internal.wrapped.lead-origins.show' => 'Read where the year\'s leads came from, for Wrapped',
                'api.internal.wrapped.clients.show' => 'Read each client\'s own yearly Wrapped counts and dates',
            ],
        ],
    ],
];
