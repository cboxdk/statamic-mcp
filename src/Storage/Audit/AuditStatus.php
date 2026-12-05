<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Storage\Audit;

/**
 * Every status an audit record is written with.
 *
 * Tool calls record success, warning, error or validation_error; registered
 * action writes record admitted, then completed, replayed, failed or denied.
 * The Control Panel's activity filter and badges are built from this list, so
 * a writer that records a new status adds a case here, not a string.
 */
enum AuditStatus: string
{
    case Success = 'success';
    case Warning = 'warning';
    case Error = 'error';
    case ValidationError = 'validation_error';
    case Admitted = 'admitted';
    case Completed = 'completed';
    case Replayed = 'replayed';
    case Failed = 'failed';
    case Denied = 'denied';

    public function label(): string
    {
        return __('statamic-mcp::cp.statuses.' . $this->value);
    }

    /** A Statamic badge color. */
    public function color(): string
    {
        return match ($this) {
            self::Success, self::Completed => 'green',
            self::Warning => 'yellow',
            self::Error, self::Failed => 'red',
            self::ValidationError, self::Denied => 'orange',
            self::Admitted => 'blue',
            self::Replayed => 'purple',
        };
    }

    /** @return list<array{value: string, label: string, color: string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $status): array => ['value' => $status->value, 'label' => $status->label(), 'color' => $status->color()],
            self::cases(),
        );
    }
}
