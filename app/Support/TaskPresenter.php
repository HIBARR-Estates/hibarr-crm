<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\Task;
use App\Services\PermissionService;
use App\Services\TaskVisibilityService;

/**
 * The one Task -> frontend array shape, shared by every surface that needs
 * to open a task in the redesigned Tasks workspace's modals (the Tasks page
 * itself, and — behind the same crm.tasks-workspace-redesign flag — the
 * classic Dashboard, Deal workspace, and Lead workspace task tabs).
 *
 * Originally lived on TaskController as presentTask()/TASK_FRONTEND_*; the
 * list view and the create/update responses used to diverge (raw
 * toFrontendArray() vs. a hand-built array), which is why linked records and
 * attachments could vanish right after saving until the next full list
 * reload replaced the mismatched shape — kept in one place since to make
 * sure that can't happen again, and now reused wherever else a task needs
 * to carry checklist/attachment/linked-record data for those modals.
 *
 * Callers must eager-load self::RELATIONS (+ withCount on self::COUNTS)
 * first — present() only reads what's already loaded, it doesn't lazy-load
 * anything itself.
 */
class TaskPresenter
{
    public const RELATIONS = [
        'project:id,project_name,project_short_code',
        'users:id,name,image',
        'createBy:id,name,image',
        'addedByUser:id,name,image',
        'category:id,category_name,action',
        'labels',
        'boardColumn:id,column_name,slug,label_color',
        // A deal's lead contact drives the category quick-action when the task
        // hangs off the deal rather than the lead. The extra columns are the
        // ones PermissionService::checkAccess() reads.
        'deals.contact:id,client_name,company_name,mobile,client_email,added_by,lead_owner',
        'leads',
        'properties',
        'developerProjects:id,name',
        'subtasks:id,task_id,title,status',
    ];

    public const COUNTS = [
        'files',
        'notes',
        'comments',
        'subtasks',
        'completedSubtasks',
    ];

    public static function present(Task $task, bool $includeFiles = false): array
    {
        $payload = [
            'id' => $task->id,
            'heading' => $task->heading,
            'description' => $task->description,
            'due_date' => Task::wallClockString($task->due_date),
            'start_date' => Task::wallClockString($task->start_date),
            'priority' => $task->priority,
            'status' => $task->boardColumn->slug ?? 'to_do',
            'board_column_id' => $task->board_column_id,
            'completed_on' => Task::wallClockString($task->completed_on),
            'project' => $task->project ? [
                'id' => $task->project->id,
                'project_name' => $task->project->project_name,
                'project_short_code' => $task->project->project_short_code,
            ] : null,
            'category' => $task->category ? [
                'id' => $task->category->id,
                'category_name' => $task->category->category_name,
                'action' => $task->category->action,
            ] : null,
            'users' => $task->users->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'image' => $user->image ? $user->image_url : null,
                ];
            })->toArray(),
            'labels' => $task->labels->map(function ($label) {
                return [
                    'id' => $label->id,
                    'label_name' => $label->label_name,
                    'label_color' => $label->label_color,
                ];
            })->toArray(),
            'subtasks' => $task->relationLoaded('subtasks')
                ? $task->subtasks->map(fn ($subtask) => [
                    'id' => $subtask->id,
                    'title' => $subtask->title,
                    'status' => $subtask->status,
                ])->toArray()
                : [],
            'files_count' => $task->files_count ?? 0,
            'notes_count' => $task->notes_count ?? 0,
            'comments_count' => $task->comments_count ?? 0,
            'subtasks_count' => $task->subtasks_count ?? 0,
            'completed_subtasks_count' => $task->completed_subtasks_count ?? 0,
            'created_at' => $task->created_at->toISOString(),
            'updated_at' => $task->updated_at->toISOString(),
            'added_by' => $task->added_by,
            'assigner' => TaskVisibilityService::formatAssigner($task),
            'created_by' => TaskVisibilityService::formatAssigner($task),
            'deals' => $task->deals->map(function ($deal) {
                return [
                    'id' => $deal->id,
                    'name' => $deal->name,
                    // The deal's lead contact, so a task attached to a deal can
                    // still run the category quick-action against that lead.
                    // Null when the user may not view it — the banner then falls
                    // back to "no lead to call" rather than leaking contact
                    // details.
                    'lead' => self::visibleLeadSummary($deal->contact),
                ];
            })->toArray(),
            'leads' => $task->leads->map(function ($lead) {
                // Same permission gate as a deal's contact: a directly linked
                // lead still belongs to a record the viewer may not open, so
                // mobile/client_email are withheld and only the link chip
                // fields survive.
                $summary = self::visibleLeadSummary($lead);

                if ($summary === null) {
                    return [
                        'id' => $lead->id,
                        'client_name' => $lead->client_name,
                        'company_name' => $lead->company_name,
                        'mobile' => null,
                        'client_email' => null,
                    ];
                }

                return $summary;
            })->toArray(),
            'developer_projects' => $task->developerProjects->map(function ($project) {
                return [
                    'id' => $project->id,
                    'name' => $project->name,
                ];
            })->toArray(),
            'properties' => $task->properties->map(function ($property) {
                return [
                    'id' => $property->id,
                    'name' => $property->title,
                ];
            })->toArray(),
        ];

        if ($includeFiles && $task->relationLoaded('files')) {
            $payload['files'] = self::serializeFiles($task);
        }

        // A caller presenting many tasks looks these up in one query first
        // (FollowUpLinker::decorateSourceUuids); asking again here would cost
        // two queries per task.
        if (array_key_exists('source_email_message_id', $task->getAttributes())) {
            $payload['source_email_message_id'] = $task->getAttribute('source_email_message_id');
        } else {
            try {
                $payload['source_email_message_id'] = app(\App\Email\FollowUps\FollowUpLinker::class)
                    ->sourceUuidFor($task);
            } catch (\Throwable) {
                $payload['source_email_message_id'] = null;
            }
        }

        // Server-decided edit/delete for this viewer (crm.record-access-ui); the key is absent while it is off.
        if (\App\Services\Visibility\RecordAccessPresenter::enabled() && user() !== null) {
            $payload['access'] = app(\App\Services\Visibility\RecordAccessPresenter::class)->forTask($task, user());
        }

        return $payload;
    }

    /**
     * The lead fields the category quick-action needs (call / email).
     *
     * @return array{id: int, client_name: ?string, company_name: ?string, mobile: ?string, client_email: ?string}
     */
    private static function leadSummary(Lead $lead): array
    {
        return [
            'id' => $lead->id,
            'client_name' => $lead->client_name,
            'company_name' => $lead->company_name,
            // Contact fields drive the category quick-action (call/email).
            'mobile' => $lead->mobile,
            'client_email' => $lead->client_email,
        ];
    }

    /**
     * A deal's contact, but only for a user allowed to view that lead —
     * otherwise the task payload would hand out a phone number for a record the
     * agent cannot open.
     */
    private static function visibleLeadSummary(?Lead $lead): ?array
    {
        if ($lead === null) {
            return null;
        }

        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);

        return ($access['canAccess'] ?? false) ? self::leadSummary($lead) : null;
    }

    /**
     * Permission-scoped file payloads — only call after the caller has
     * eager-loaded `files` with view_task_files === 'added' filtering applied.
     *
     * @return array<int, array{id: int, filename: string, size: int, download_url: string}>
     */
    public static function serializeFiles(Task $task): array
    {
        return $task->files->map(fn ($file) => [
            'id' => $file->id,
            'filename' => $file->filename,
            'size' => (int) $file->size,
            'download_url' => route('task_files.download', md5((string) $file->id)),
        ])->toArray();
    }
}
