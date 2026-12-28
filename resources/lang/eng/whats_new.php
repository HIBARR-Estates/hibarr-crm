<?php

/*
| What's New — user-facing copy. Entry copy lives under entries.<slug>; the
| slug matches feature_announcements.slug (written by a migration). Add the
| same keys to de, tr and ru, and bump I18N_DICT_VERSION in resources/js/lib/i18n.ts.
| Guide steps are entries.<slug>.guide.1 … guide.N where N = guide_steps.
*/

return [
    'menu' => [
        'label' => "What's New",
        'new_badge' => 'New',
        'unseen_count' => '{{count}} new',
    ],

    'banner' => [
        'label' => 'New in the CRM',
        'new' => 'New',
        'cta' => 'See what\'s new',
        'dismiss' => 'Dismiss',
        'more' => '+{{count}} more new',
    ],

    'page' => [
        'title' => "What's New",
        'subtitle' => 'New features and improvements in the CRM, how to use them, and a guided tour for each.',
        'new_for_you' => 'New for you',
        'new_for_you_hint' => 'Open a feature to read how it works. Once opened, it no longer counts as new.',
        'earlier' => 'Earlier',
        'guided_tours' => 'Guided tours',
        'guided_tours_hint' => 'Every walkthrough in the CRM. Start one to be shown around that page.',
        'filter_label' => 'Filter by area',
        'all_categories' => 'All',
        'search_placeholder' => 'Search features',
        'search_label' => 'Search features',
        'empty_new' => "You're all caught up. Nothing new since your last visit.",
        'empty_all' => 'Nothing has been announced yet.',
        'no_results' => 'No features match your search.',
        'no_tours' => 'No guided tours are available for your account yet.',
        'kind_new' => 'New',
        'kind_improved' => 'Improved',
        'unread' => 'Not opened yet',
        'has_tour' => 'Guided tour',
        'completed' => 'Completed',
        'start' => 'Start',
        'replay' => 'Replay',
        'start_tour' => 'Start guided tour',
        'go_to_feature' => 'Go to feature',
        'close' => 'Close',
        'how_to_use' => 'How to use it',
        'published_on' => 'Released {{date}}',
        'view_details' => 'View details',
        'starting_tour' => 'Opening the tour…',
        'replay_guide' => 'Replay guide',
        'show_more' => 'Show more ({{count}} more)',
    ],

    'categories' => [
        'general' => 'General',
        'dashboard' => 'Dashboard',
        'leads' => 'Leads',
        'deals' => 'Deals',
        'tasks' => 'Tasks',
        'meetings' => 'Meetings',
        'calls' => 'Calls',
        'properties' => 'Properties',
        'projects' => 'Projects',
        'partners' => 'Partners',
        'reports' => 'Reports',
        'settings' => 'Settings',
        'agent-workspace' => 'Agent workspace',
    ],

    'errors' => [
        'not_found' => 'This feature is not available to you.',
        'no_tour_target' => 'There is nothing to run this tour on yet. Open a record of this type first.',
        'tour_failed' => 'The tour could not be opened. Please try again.',
    ],

    // The What's New page's own walkthrough (tourId whats-new-v1).
    'tour' => [
        'next' => 'Next',
        'back' => 'Back',
        'done' => 'Done',
        'skip' => 'Skip',
        'steps' => [
            'header' => [
                'title' => 'Everything new in one place',
                'body' => 'Each time we add or improve something in the CRM, it is announced here with a short guide.',
            ],
            'filters' => [
                'title' => 'Find a feature',
                'body' => 'Filter by area of the CRM, or search by name.',
            ],
            'new_for_you' => [
                'title' => "What you haven't seen yet",
                'body' => "Features released recently that you haven't opened. Open one to read how it works and start its tour. The number on the sidebar counts these.",
            ],
            'earlier' => [
                'title' => 'Everything released before',
                'body' => 'Older features, grouped by month. Open any of them again whenever you need the guide.',
            ],
            'guided_tours' => [
                'title' => 'Every guided tour',
                'body' => 'All the walkthroughs in the CRM. Start one and you are taken to its page with the tour running.',
            ],
            'closing' => [
                'title' => "You're ready",
                'body' => "Come back via What's New at the bottom of the sidebar. Replay this guide anytime from Replay guide in the header.",
            ],
        ],
    ],

    // Guided tours listed on the page, keyed by tourId (tour-registry.json).
    'tours' => [
        'whats-new-v1' => [
            'title' => "What's New",
            'description' => 'How this page works: new features, older ones, and the tours.',
        ],
        'personal-dashboard-v1' => [
            'title' => 'Your dashboard',
            'description' => 'Your day at a glance: the numbers, your task queue, pipelines and agenda.',
        ],
        'team-dashboard-v1' => [
            'title' => 'Team dashboard',
            'description' => 'Network totals, the network map, commission trends and recent commissions.',
        ],
        'leads-list-v1' => [
            'title' => 'Leads list',
            'description' => 'Counts, quick filters, search, import and bulk actions on the leads list.',
        ],
        'lead-redesign-v1' => [
            'title' => 'Lead page',
            'description' => "A lead's status, next best action, AI summary, tabs and quick actions. Opens your most recent lead.",
        ],
        'deals-list-v1' => [
            'title' => 'Deals list',
            'description' => 'Table and board views, pipelines, filters and bulk actions on the deals list.',
        ],
        'deal-redesign-v1' => [
            'title' => 'Deal page',
            'description' => "A deal's value, pipeline stages and requirements, AI summary and tabs. Opens your most recent deal.",
        ],
        'tasks-list-v1' => [
            'title' => 'Tasks',
            'description' => 'List and board views, quick filters, grouping and bulk actions for tasks.',
        ],
        'preferences-v1' => [
            'title' => 'Preferences',
            'description' => 'Your timezone, in-app alerts and which notifications you get.',
        ],
        'reminder-preferences-v1' => [
            'title' => 'Reminder preferences',
            'description' => 'When you are reminded before meetings, and how to reset to the defaults.',
        ],
    ],

    'entries' => [
        'whats-new-banner' => [
            'title' => 'A banner for new features',
            'summary' => 'New features now appear in a strip at the top of the page, so you don\'t have to look for them.',
            'body' => 'When something new is released, a strip at the top of the page tells you about it. Select See what\'s new to read how it works, or close the strip to hide it. Closing it does not mark the feature as read, so it stays under What\'s New until you open it.',
            'guide' => [
                '1' => 'When a feature is released, a strip appears at the top of the page.',
                '2' => 'Select See what\'s new to open its details in What\'s New.',
                '3' => 'Select the close button to hide the strip. The feature stays under What\'s New.',
            ],
        ],
        'lead-last-contacted' => [
            'title' => 'See when a lead was last contacted',
            'summary' => 'A new card on the lead page shows the last 30 days of calls, WhatsApp messages, emails and meetings with the lead.',
            'body' => 'The card shows how long ago you last reached out and a block for each of the last 30 days: dark when you reached out, blue when the lead replied. A meeting counts once its outcome is logged as attended, partially attended or rescheduled. Notes, tasks and status changes do not count. Anyone who can open the lead sees these times, including calls and emails logged on its deals, but only the time and channel, never the content. Hover a day to see what happened: each call, email, WhatsApp message or meeting with its time. Gaps are easy to spot at a glance.',
            'guide' => [
                '1' => 'Open a lead.',
                '2' => 'Find the Contact rhythm card at the top of the right-hand sidebar, under the quick actions.',
                '3' => 'Look at the age and the blocks to decide whether to reach out today.',
            ],
        ],
        'lead-status-strip' => [
            'title' => 'A clearer status on the lead page',
            'summary' => 'The lead\'s status is now a strip of steps, with the next best step right below it.',
            'body' => 'The status moved out of the title into a strip: New, Contacted, Qualifying, Qualified and Converted, with the other statuses under Other. The current step is filled in its colour, finished steps are faded. Below it, one bar tells you what to do next, such as Start qualification or Create deal.',
            'guide' => [
                '1' => 'Open a lead.',
                '2' => 'Click a step on the status strip to change the status, or open Other for statuses like Callback or Lost.',
                '3' => 'Use the button on the bar below the strip for the next step.',
            ],
        ],
        'lead-rm-scope-pill' => [
            'title' => 'See the leads you\'re relationship manager for',
            'summary' => 'A new pill above the Leads list shows only the leads you look after as relationship manager.',
            'body' => 'When you are relationship manager for leads that someone else owns, choose Managed by me above the Leads list to see just those leads. The pill appears once you are relationship manager for at least one lead and your role lets you see more than the leads you added. If there are no pills above your list, they are not switched on for your account yet.',
            'guide' => [
                '1' => 'Open Leads.',
                '2' => 'Choose Managed by me above the list.',
                '3' => 'Open a lead to see how it is going.',
            ],
        ],
        'lead-referrer-access' => [
            'title' => 'Leads you referred, in your Leads list',
            'summary' => 'Leads you referred now show in your Leads list, even when someone else owns them.',
            'body' => 'When a lead is referred by you, it now appears in your Leads list under Referred by me, and is marked Referred by me in the list. You can open it to follow its progress. Editing it stays with its owner.',
            'guide' => [
                '1' => 'Open Leads.',
                '2' => 'Choose Referred by me above the list to see only the leads you referred. If there are no pills above the list, your referred leads are in the list with the rest.',
                '3' => 'Open a lead marked Referred by me.',
            ],
        ],
        'whats-new' => [
            'title' => "Introducing What's New",
            'summary' => 'One place to see what has been added to the CRM, how to use it, and a guided tour for each feature.',
            'body' => 'Whenever a feature is added or improved, it appears here with a short explanation and the steps to use it. Features you have not opened yet are counted on the sidebar, and menu items that are new carry a New badge for a while.',
            'guide' => [
                '1' => "Click What's New at the bottom of the sidebar. The number shows how many features you haven't opened yet.",
                '2' => 'Open a feature to read what it does and how to use it.',
                '3' => 'Click Start guided tour to be taken to the feature with a walkthrough.',
                '4' => 'Use the Guided tours section to replay any walkthrough in the CRM.',
            ],
        ],
        'personal-dashboard' => [
            'title' => 'Your personal dashboard',
            'summary' => 'A landing page built around your day: what needs you, your deals, meetings and commission.',
            'body' => 'The dashboard shows what needs you today, your leads, deals, meetings and commission as four numbers, your open tasks by due date, your open deals by pipeline, and your agenda.',
            'guide' => [
                '1' => 'Open Dashboard from the sidebar.',
                '2' => 'A red chip on a number means something needs a look. Click it to jump straight there.',
                '3' => 'Complete or reschedule a task right from its row in Needs your attention.',
            ],
        ],
        'team-dashboard' => [
            'title' => 'Team dashboard',
            'summary' => 'See how your network is doing: totals, a map of everyone below you, and commission trends.',
            'body' => 'The Team view of the dashboard shows headline counts for your whole network, a map you can pan and zoom to compare people, commission paid month by month, and the latest commission legs.',
            'guide' => [
                '1' => 'Open Dashboard and switch to the Team view.',
                '2' => 'Click a person on the network map to compare their own figures with their network.',
                '3' => 'Hover the (i) on a card to see how each number is counted.',
            ],
        ],
        'lead-page-redesign' => [
            'title' => 'The new lead page',
            'summary' => 'Status, next best action, AI summary and every part of the lead on one page.',
            'body' => "The lead page keeps the lead's status and owner at the top, suggests the next best action for its status, summarises the lead with AI, and puts notes, tasks, meetings, files and deals one tab away.",
            'guide' => [
                '1' => 'Open any lead from the leads list.',
                '2' => 'Change the status from the dropdown next to the name, and follow the banner for the next step.',
                '3' => 'Use the tabs for notes, tasks, meetings and files, and the ⋮ menu for more actions.',
            ],
        ],
        'leads-list-guide' => [
            'title' => 'Leads list guide',
            'summary' => 'A walkthrough of the leads list: counts, quick filters, search, import and bulk actions.',
            'body' => 'The leads list shows totals and overdue next actions under the title, a quick filter for what is due this week, a plain-language line of the active filters, and bulk updates once you select rows.',
            'guide' => [
                '1' => 'Open Leads from the sidebar.',
                '2' => 'Use the chips and Filters to narrow the list; the line under the filters says what you are looking at.',
                '3' => 'Select rows with the checkboxes to update several leads at once.',
            ],
        ],
        'deal-page-redesign' => [
            'title' => 'The new deal page',
            'summary' => 'Deal value, pipeline stages and their requirements, AI summary and tabs on one page.',
            'body' => 'The deal page keeps the name, value and stage pinned at the top, lets you move the deal by clicking a stage, shows what each stage requires, and puts the whole deal one tab away.',
            'guide' => [
                '1' => 'Open any deal from the deals list.',
                '2' => 'Click a stage in the pipeline to move the deal. Stages with an info icon list what they require.',
                '3' => 'Click the value to see its breakdown, and use the ⋮ menu to add a note, task or meeting.',
            ],
        ],
        'deals-list-guide' => [
            'title' => 'Deals list guide',
            'summary' => 'A walkthrough of the deals list: table and board, pipelines, filters and bulk actions.',
            'body' => 'Switch between a table for scanning and bulk actions and a board where you drag deals between stages. Pin a pipeline, add filters, and read the active filters in plain language.',
            'guide' => [
                '1' => 'Open Deals from the sidebar and pick a pipeline.',
                '2' => 'Switch between Table and Board with the toggle; drag a card on the board to move the deal.',
                '3' => 'Select rows in the table to update several deals at once.',
            ],
        ],
        'tasks-workspace' => [
            'title' => 'The tasks workspace',
            'summary' => 'List and board views, live quick filters, grouping and bulk actions for your tasks.',
            'body' => 'Tasks shows your open, overdue and due-today counts, quick filters with live counts, grouping by due date or category, and a board where you drag tasks between statuses.',
            'guide' => [
                '1' => 'Open Tasks from the sidebar.',
                '2' => 'Use the quick filters (Assigned to me, Due today, Overdue…) and Group by to organise the list.',
                '3' => 'Switch to Board to drag tasks between statuses, or select rows in List for bulk updates.',
            ],
        ],
        'preferences-guide' => [
            'title' => 'Preferences guide',
            'summary' => 'Set your timezone, your in-app alerts and which notifications you receive.',
            'body' => 'Preferences holds your timezone (every time in the CRM follows it), how in-app alerts appear, and which notifications you get by email, in-app and push.',
            'guide' => [
                '1' => 'Open your account menu at the bottom of the sidebar and choose Preferences.',
                '2' => 'Pick your timezone, or keep it in sync with your browser.',
                '3' => 'Turn off any notification type you do not want.',
            ],
        ],
        'reminder-preferences-guide' => [
            'title' => 'Reminder preferences guide',
            'summary' => 'Choose how long before a meeting you are reminded.',
            'body' => 'Set one or more reminder times before your meetings, turn reminders off, or go back to the defaults of 1 hour, 30, 15 and 5 minutes.',
            'guide' => [
                '1' => 'Open your account menu and choose Reminder preferences.',
                '2' => 'Add, change or remove reminder times, then Save.',
                '3' => 'Use Reset to defaults to go back to the standard times.',
            ],
        ],
        'agent-teams' => [
            'title' => 'Agent teams',
            'summary' => "Group agents into teams and choose what teammates can see of each other's work.",
            'body' => "Create teams with a team lead and members, and decide whether teammates can view or manage each other's leads, deals, tasks, calls and meetings. A team lead always sees and edits their members' records, and nobody gets more than their role already allows.",
            'guide' => [
                '1' => 'Open Settings and choose Agent teams.',
                '2' => 'Click Add team, name it and, if you like, choose a team lead.',
                '3' => 'Set what members see of each other for leads, deals, tasks, calls and meetings: Hidden, View or Manage.',
                '4' => "Add the team's people with Add people, then click Create team. Each person can be in only one team.",
                '5' => 'To change a team later, click Manage in its row. Use Custom access to give one person different access.',
            ],
        ],
        'lead-relationship-managers' => [
            'title' => 'Relationship managers on leads',
            'summary' => 'Add a relationship manager to a lead so a second agent can work it alongside the owner.',
            'body' => 'A relationship manager works a lead together with its owner and can see and edit it just as the owner can. Add or remove them from the lead page.',
            'guide' => [
                '1' => 'Open a lead.',
                '2' => 'In the header, next to Relationship managers, click Add relationship manager.',
                '3' => 'Search for an agent and pick them. They appear in the list straight away.',
                '4' => 'To remove one, click their avatar, or reopen the dialog and click Remove next to their name.',
            ],
        ],
        'lead-financial-assessments' => [
            'title' => 'Financial assessments',
            'summary' => 'Record a lead\'s finances, keep them up to date, and filter your leads by them.',
            'body' => 'The new Financials tab on a lead holds dated snapshots of their income, savings and commitments. Each update is saved as a new snapshot, so you can always see what changed, and you can find leads by what they can afford in the Leads list.',
            'guide' => [
                '1' => 'Open a lead and choose the Financials tab.',
                '2' => 'Click Start assessment (or Update assessment once there is one) and add each income, saving, funding source or commitment with Add line.',
                '3' => 'Set the amount, currency and how sure you are (Confirmed, Likely or Uncertain) on each line. Everything saves as you go; use Save and close to come back later.',
                '4' => 'Click Review and finalise to check the totals and freeze the figures. A draft is not counted until you do this.',
                '5' => 'To record that you have checked the proof, click Mark as verified on the current assessment.',
                '6' => 'Click Compare assessments to see what changed between two snapshots. In the Leads list, open Filters and choose Financial to find leads by what they can afford.',
            ],
        ],
        'automation-categories-pages-errors' => [
            'title' => 'Automation categories, pages and clearer save errors',
            'summary' => 'Group automations by category, page through the list, and see exactly why a save was rejected.',
            'body' => 'The automations list now has its own page for every screen, a page selector, and category filters next to Active and Paused. When an automation can\'t be saved, you now get a message naming the step and what to fix. Lead "Set field value" steps can update many more lead fields, picked from dropdowns by name.',
            'guide' => [
                '1' => 'Open Settings, then Automation, then Automations. Use the category buttons under Active and Paused to filter the list, and the page buttons at the bottom to move between pages.',
                '2' => 'Open an automation and type a Category (or pick one you\'ve used before) next to Priority, then save.',
                '3' => 'On a lead automation, add a Set field value step. Choose the field, such as Lead Status, Lead Owner or Lead Category, then choose the value from the dropdown.',
            ],
        ],
        'automation-nova-message' => [
            'title' => 'Send Nova messages from automations',
            'summary' => 'Deal and lead automations can now message your team in Zoho Cliq through Nova.',
            'body' => 'Add a Send Nova message step to any deal or lead automation to notify colleagues in Zoho Cliq when it runs. Write the message with merge tags, check it in the preview, and choose who gets it: the deal owner, lead owner, team members or specific @hibarr.de addresses. Run details show who received the message and who was skipped.',
            'guide' => [
                '1' => 'Open Settings, then Automation, then Automations, and open or create a deal or lead automation.',
                '2' => 'Add a step and choose Send Nova message.',
                '3' => 'Write the message. Use the tag picker to insert merge fields such as the client name.',
                '4' => 'Optionally, add a card title.',
                '5' => 'Under Send to, tick who should get it, or pick specific users or type @hibarr.de addresses, then save.',
            ],
        ],
        'lead-dossier-engagement' => [
            'title' => 'Clearer marketing engagement on leads',
            'summary' => 'See at a glance which marketing steps a lead has taken.',
            'body' => 'In the Dossier on a lead, Marketing engagement now shows the contact score on top and a checklist below it: a green tick for each step the lead has taken and an empty circle for the rest. Overview and Marketing engagement now open one at a time, and Overview is open when you arrive.',
            'guide' => [
                '1' => 'Open a lead and find the Dossier on the right.',
                '2' => 'Click Marketing engagement to see the contact score and the checklist. Click Overview to go back.',
            ],
        ],
        'automation-manual-run' => [
            'title' => 'Run an automation yourself',
            'summary' => 'Run any automation on a lead or deal you pick, whenever you want.',
            'body' => 'Open an automation and click Run now to run it once for one lead or deal, without waiting for its trigger. Its conditions, wait and steps still apply, and the run shows up in Run history. For automations that should only ever run on demand, choose the new Manual trigger. The automations list is now always in the same order (highest priority first, then name), and its Runs column counts runs, not individual steps.',
            'guide' => [
                '1' => 'Open Settings, then Automation, then Automations.',
                '2' => 'Open the ⋮ menu of an automation and choose Run now, or open the automation and click Run now.',
                '3' => 'Search for the lead or deal and pick it.',
                '4' => 'Click Run automation. The result is in Run history.',
            ],
        ],
        'call-audio-settings' => [
            'title' => 'Call audio settings',
            'summary' => 'Set how every call sounds from one place, instead of each agent tuning their own.',
            'body' => 'Call managers now set the microphone processing, gain and codec order for all lines or for a single line in Settings, Call Bridge, Audio. It applies to every call and agents can no longer change it in the phone dock. You can test the values on screen before saving.',
            'guide' => [
                '1' => 'Open Settings, then Call Bridge, then the Audio tab.',
                '2' => 'In All lines, pick a profile, set the gain and the switches, then click Save. To treat one line differently, click Override a line and change only what should differ.',
                '3' => 'In Test recording, choose All lines or a line, click Record 10 s and speak, then use Play processed and Play raw microphone to compare. The recording stays in your browser.',
            ],
        ],
        'lead-contact-timer-hold-after-hours' => [
            'title' => 'Hold the contact timer, and out-of-hours response times',
            'summary' => 'Pause a lead\'s contact timer when you are waiting on the client, and see when it starts for leads that arrive out of hours.',
            'body' => 'Leads that arrive outside a channel\'s working hours can now have their own start time and response time, so the timer starts at a set time on the next working day instead of counting from the moment they came in. People with permission can also pause a running timer, with an optional reason, and resume it later. A paused timer keeps the time it had left and is not marked late.',
            'guide' => [
                '1' => 'Open a lead whose contact timer is running. If you are allowed to, click Pause timer, add a reason if you like, and click Pause.',
                '2' => 'While it is paused, the banner shows who paused it and why. Click Resume timer when you are ready and the remaining time starts counting again.',
                '3' => 'For a lead that arrived out of hours, the banner shows when the timer starts. Nothing counts down until then.',
            ],
        ],
        'leads-table-v2' => [
            'title' => 'Leads list without sideways scrolling',
            'summary' => 'The Leads list now fits your screen, with the facts you need together in each row.',
            'body' => 'The Leads list has six columns instead of eleven, so you no longer scroll sideways. The name, temperature, email and phone sit together, the next step shows its time to contact, and Category and Source share a column. A lead with several categories shows the first one and a +N button.',
            'guide' => [
                '1' => 'Open Leads. Each row shows the lead with its temperature, email and phone, then the next step and, if it has one, the time to contact with its Call button.',
                '2' => 'In the Category and Source column, click +N to see every category of a lead.',
                '3' => 'To sort by when a lead was added, use the sort arrows next to Added in the Lead header. The added date also shows when you hover over a lead.',
            ],
        ],
        'deals-table-v2' => [
            'title' => 'Deals list without sideways scrolling',
            'summary' => 'The Deals list now fits your screen, and you can change a deal\'s agent right from the row.',
            'body' => 'The Deals list has five columns plus a menu instead of eight, so you no longer scroll sideways. The deal, its contact and phone sit together, Stage and Source share a column, and Updated and Created share another. The agent shows as plain text with a small pencil: click it to pick another agent, and the row updates at once.',
            'guide' => [
                '1' => 'Open Deals. Each row shows the deal with its contact and phone, then the stage with the source, the value, the agent with the deal watchers, and when it was updated.',
                '2' => 'To change the agent, hover over the row and click the small pencil next to the agent. Search, pick an agent or Unassigned, and the change saves at once. Click Undo in the message if it was a mistake.',
                '3' => 'The pencil only shows for people who may reassign the deal, and not for locked deals.',
            ],
        ],
        'tasks-table-v2' => [
            'title' => 'Tasks list without sideways scrolling',
            'summary' => 'The Tasks list now fits your screen, and you can change status and assignees right from the row.',
            'body' => 'The Tasks list has four columns plus a menu instead of seven, so you no longer scroll sideways. The related lead or deal stays under the title, the created date sits under the due date, and the assigner sits under the assignees. Status is a dropdown in the row, and a small pencil next to the assignees lets you pick several people at once.',
            'guide' => [
                '1' => 'Open Tasks in the list view. Each row shows the task with its lead or deal, the status, the due date, and who it is assigned to.',
                '2' => 'To change the status, click it and pick another one. It saves at once, and the message has an Undo button.',
                '3' => 'To change the assignees, hover over the row and click the small pencil next to the assignees. Tick the people, then click Done. A task always keeps at least one assignee. The pencil only shows for people who may edit the task.',
            ],
        ],
        'properties-table-v2' => [
            'title' => 'Properties list without sideways scrolling',
            'summary' => 'The Properties list now fits your screen, with type, sale type, status and visibility grouped.',
            'body' => 'The Properties list (list view) has six columns plus a menu instead of ten, so you no longer scroll sideways. Type and sale type share a column, status and visibility share another, and the project shows under the property. The grid view is unchanged.',
            'guide' => [
                '1' => 'Open Properties and choose the list view. Each row shows the property with its reference and project, the type with the sale type, the location, the price, and the status with its visibility.',
                '2' => 'Use the sort arrows in the Property, Price and Created headers. Row actions are in the menu at the end of each row.',
            ],
        ],
        'agents-table-v2' => [
            'title' => 'Agents list without sideways scrolling',
            'summary' => 'The Agents list now fits your screen, with each agent\'s contact details under their name.',
            'body' => 'The Agents list has five columns plus a menu instead of seven, so you no longer scroll sideways. The email and phone number sit under the agent\'s name, and the category shows as a tag.',
            'guide' => [
                '1' => 'Open Agents. Each row shows the agent with their email and phone, the category, the status, the number of deals and when the agent was created.',
                '2' => 'Use the sort arrows next to Agent and Created. Row actions are in the menu at the end of each row.',
            ],
        ],
        'offers-table-v2' => [
            'title' => 'Offers list without sideways scrolling',
            'summary' => 'The Offers list now fits your screen, with the developer, value and usage grouped.',
            'body' => 'The Offers list has five columns plus a menu instead of nine, so you no longer scroll sideways. The developer sits under the offer name, the value and cap under the type, and the unit types and applications share a Usage column. View, edit and delete are in the menu at the end of each row.',
            'guide' => [
                '1' => 'Open Offers. Each row shows the offer with its developer, the type with its value and cap, the usage, the date range and an Active switch.',
                '2' => 'Use the switch to turn an offer on or off. Click the menu at the end of the row for View, Edit and Delete (Delete only shows for inactive offers).',
            ],
        ],
        'developers-table-v2' => [
            'title' => 'Developer and project tables without sideways scrolling',
            'summary' => 'Construction projects and a developer\'s projects and offers now fit your screen.',
            'body' => 'The Construction Projects list has four columns plus a menu instead of eight, a developer\'s project table has four, and its offers table has three. The location, status and price are grouped under the project, and the actions are in the menu at the end of each row.',
            'guide' => [
                '1' => 'Open Properties and the Construction Projects tab, or open a developer. Each project row shows the name with its reference, the location, the status with the starting price, and the inventory.',
                '2' => 'Use the menu at the end of the row to view, edit or set up the expose for a project. Projects are deleted from the Construction Projects list.',
            ],
        ],
        'requests-table-v2' => [
            'title' => 'Request queues without sideways scrolling',
            'summary' => 'Availability, edit access and publish requests now fit your screen, with Approve and Deny as buttons.',
            'body' => 'The three request queues have four columns plus the action buttons instead of seven. The requesting and responsible agents share one cell, status and date share another, and View details is in the menu at the end of the row. Approve and Deny (Reject for publish requests) stay as buttons on rows you can answer.',
            'guide' => [
                '1' => 'Open Availability requests, Edit access requests or Publish requests from Properties. Each row shows the property, the agents, the message, and the status with its date.',
                '2' => 'On a pending row, click Approve or Deny. Use the menu at the end of the row to see the full request.',
            ],
        ],
        'crm-events-table-v2' => [
            'title' => 'CRM events log without sideways scrolling',
            'summary' => 'The CRM events log now fits your screen, with related details read together.',
            'body' => 'The CRM events log has five columns instead of nine. The event name reads with its message, the origin with its source, the direction with its status, and the user with the record it touched. Sorting by Occurred still works.',
            'guide' => [
                '1' => 'Open CRM events. Each row shows the event and its message, the origin and source, the direction and status, the user and the record, and when it happened.',
                '2' => 'Click the Occurred header to sort, and hover the time to see the exact date.',
            ],
        ],
        'reports-table-v2' => [
            'title' => 'Saved summaries and locations without sideways scrolling',
            'summary' => 'Saved AI summaries and project locations now fit your screen.',
            'body' => 'Saved AI summaries have three columns plus a menu instead of five, with the author and date together and View and Delete in the menu. Project locations have three columns plus a menu instead of seven: the country keeps its own column, and the attraction, infrastructure and airport counts sit under the location name.',
            'guide' => [
                '1' => 'Open Reports, then Saved AI Summaries, or open Project Locations. Each row shows the main details together.',
                '2' => 'Use the menu at the end of the row: View or Delete on a summary, Edit or Delete on a location.',
            ],
        ],
        'tab-tables-v2' => [
            'title' => 'Deal and lead tabs without sideways scrolling',
            'summary' => 'The tables inside the deal, lead and agent pages now fit your screen.',
            'body' => 'The tables in the Follow-ups, Proposals, History, GDPR, Recommendations and Offers tabs of a deal, the Follow-ups and Deals tabs of a lead, and the Deals tab of an agent now have fewer columns, so you no longer scroll sideways. Related details sit together, such as the meeting type under the date, the proposal issue date under its number, and the user with the date in the history.',
            'guide' => [
                '1' => 'Open a deal, lead or agent and go to one of the tabs. Each row now groups its related details in one cell.',
                '2' => 'Row actions are in the menu at the end of the row, and the Join call link stays visible on follow-ups.',
            ],
        ],
        'mlm-tables-v2' => [
            'title' => 'MLM tables without sideways scrolling',
            'summary' => 'The MLM admin and agent tables now fit your screen.',
            'body' => 'The commission ledger, agent metrics, cycles, levels, level rules and level history on the admin side, and My commissions, My deals, My network, invitations and My level on the agent side now have fewer columns, so you no longer scroll sideways. Related details sit together, such as the type and level, the amount and its percentage, or the status and date.',
            'guide' => [
                '1' => 'Open the MLM section. Each row now groups its related details in one cell.',
                '2' => 'Row actions are in the menu at the end of the row, and amounts stay right-aligned.',
            ],
        ],
        'zoom-meetings-from-crm' => [
            'title' => 'Zoom meetings created for you',
            'summary' => 'Leave the Zoom link empty and the CRM creates the meeting in your Zoom account.',
            'body' => 'When you schedule a Zoom meeting, you no longer have to create it in Zoom and paste the link. Connect Zoom once in the Integrations Hub, and the CRM creates the meeting, invites the guests and fills in the Join link. Changes and cancellations are sent to Zoom too.',
            'guide' => [
                '1' => 'Open the Integrations Hub from the CRM menu and connect Zoom.',
                '2' => 'Schedule a meeting, choose Zoom and leave the meeting link empty.',
                '3' => 'Save. The Join link appears on the meeting once Zoom has created it. You can still paste your own Zoom link instead.',
            ],
        ],
        'deal-lead-search' => [
            'title' => 'Find any lead when you work on a deal',
            'summary' => 'The lead box in the deal forms now searches every lead you can access.',
            'body' => 'When you create or edit a deal, type a name, email, phone number or company to find the lead, however long ago it was added. You only see leads you have access to.',
            'guide' => [
                '1' => 'Open Deals and add a new deal, or edit an existing one.',
                '2' => 'Type part of the name, email, phone number or company in the lead box and pick the lead.',
            ],
        ],
        'qualification-deal-mapping' => [
            'title' => 'Save call answers to deals',
            'summary' => 'Answers from a qualification call can now fill deal fields, not only lead fields.',
            'body' => 'Answers from a qualification call can be saved to all of the lead\'s open deals when the call ends, to new deals when they are created, or both, so nobody types them twice. With Save to deals you can also save a finished call yourself: pick the deals and see what will change first. This works once rules are set up for the script.',
            'guide' => [
                '1' => 'Open a lead, go to the Qualification tab and open a finished call.',
                '2' => 'Click Save to deals, pick one or more deals, check what will change and save.',
                '3' => 'To set up the rules, you need permission to manage the script mapping: open Qualification script field mapping, choose a script and open the Deal fields tab.',
                '4' => 'Click Add rule and choose All pipelines or the pipelines you want.',
                '5' => 'Choose when to save, pick a deal field for each question and click Save mapping.',
            ],
        ],
        'softphone-call-bar' => [
            'title' => 'Keep working while you are on a call',
            'summary' => 'The call popup can now shrink to a slim bar.',
            'body' => 'Minimise the call popup to see the page behind it. The bar shows who you are talking to and how long, with mute and end one click away. Your next call opens the way you left it, in this browser.',
            'guide' => [
                '1' => 'During a call, click the minimise button at the top right of the call popup.',
                '2' => 'Mute or end the call from the bar.',
                '3' => 'Click the name in the bar to open the full popup again.',
            ],
        ],
    ],
];
