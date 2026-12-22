<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class BulkActionCompleted extends BaseNotification
{
    protected string $module;
    protected string $actionType;
    protected int $count;
    protected array $records;
    protected int $sampleLimit = 10;
    /** The run stopped before it reached every selected record; $records are the ones it did. */
    protected bool $stopped = false;

    /**
     * @param array<int, array{label: string, url?: string|null}> $records
     */
    public function __construct(string $module, string $actionType, int $count, array $records = [], bool $stopped = false)
    {
        $this->module = $module;
        $this->actionType = $actionType;
        $this->count = $count;
        $this->records = $records;
        $this->stopped = $stopped;
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $moduleLabel = $this->getModuleLabel();
        $actionLabel = $this->getActionLabel();

        // Ensure branding + domain-specific links work with your BaseNotification
        $this->company = $notifiable->company ?? company();
        $build = parent::build($notifiable);

        $url = $this->buildDashboardUrl();
        $intro = $this->stopped
            ? "Your bulk {$actionLabel} action for {$moduleLabel} stopped before it was finished. Below are the records it did update:"
            : "Your bulk {$actionLabel} action for {$moduleLabel} has completed. Below are the updated records:";
        $outcome = $this->stopped ? 'stopped early' : 'completed';
        $records = $this->getRenderableRecords();
        $sampleRecords = array_slice($records, 0, $this->sampleLimit);
        $actionDescription = $this->getActionDescription($records);

        $build
            ->subject("{$moduleLabel} bulk {$actionLabel} {$outcome} - " . config('app.name'))
            ->view('mail.bulk-action-completed', [
                'url' => $url,
                'actionUrl' => $url,
                'themeColor' => $this->company?->header_color,
                'actionText' => 'Open Dashboard',
                'notifiableName' => $notifiable->name,
                'moduleLabel' => $moduleLabel,
                'actionLabel' => $actionLabel,
                'intro' => $intro,
                'actionDescription' => $actionDescription,
                'records' => $records,
                'sampleRecords' => $sampleRecords,
                'recordCount' => $this->count > 0 ? $this->count : count($records),
                'recordNoun' => $this->getRecordNoun(),
            ]);

        parent::resetLocale();

        return $build;
    }

    protected function getModuleLabel(): string
    {
        return match ($this->module) {
            'deal' => 'Deals',
            'task' => 'Tasks',
            default => ucfirst($this->module),
        };
    }

    protected function getActionLabel(): string
    {
        return match ($this->actionType) {
            'change-status' => 'status update',
            'change-deal-agents' => 'agent reassignment',
            'milestone' => 'milestone update',
            'delete' => 'deletion',
            default => str_replace('-', ' ', $this->actionType),
        };
    }

    /**
     * @param array<int, array{label: string, url: string}> $records
     */
    protected function getActionDescription(array $records): string
    {
        $hasLinkableRecord = collect($records)->contains(function (array $record): bool {
            return trim((string) ($record['url'] ?? '')) !== '';
        });

        if ($hasLinkableRecord) {
            return 'Click a link to view any updated records.';
        }

        return 'Review the full bulk action results from your dashboard using the button below.';
    }

    /**
     * @return array<int, array{label: string, url: string}>
     */
    protected function getRenderableRecords(): array
    {
        return array_values(array_filter(array_map(function (array $record): ?array {
            $recordLabel = trim((string) ($record['label'] ?? ''));
            $recordUrl = trim((string) ($record['url'] ?? ''));

            if ($recordLabel === '') {
                return null;
            }

            return [
                'label' => $recordLabel,
                'url' => $recordUrl,
            ];
        }, $this->records)));
    }

    protected function getRecordNoun(): string
    {
        return match ($this->module) {
            'deal' => 'deals',
            'task' => 'tasks',
            default => strtolower($this->module) . 's',
        };
    }

    protected function buildDashboardUrl(): string
    {
        $defaultUrl = route('dashboard');

        if (!$this->company || !module_enabled('Subdomain') || empty($this->company->sub_domain)) {
            return $defaultUrl;
        }

        $scheme = config('app.redirect_https') ? 'https' : 'http';
        $path = parse_url($defaultUrl, PHP_URL_PATH) ?: '/dashboard';
        $query = parse_url($defaultUrl, PHP_URL_QUERY);

        $tenantUrl = $scheme . '://' . $this->company->sub_domain . $path;

        if (!empty($query)) {
            $tenantUrl .= '?' . $query;
        }

        return $tenantUrl;
    }
}

