<?php

namespace App\Exports;

use App\Models\BoardItemTimeSession;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * The Time Tracking Log's "Export to Excel": one row per session, newest first like the log,
 * dates and times in the browser's own time zone, then a total row.
 */
class BoardItemTimeSessionsExport implements FromArray, WithHeadings, WithTitle
{
    /**
     * @param  Collection<int, BoardItemTimeSession>  $sessions  with `user` loaded
     */
    public function __construct(
        private readonly string $item_name,
        private readonly string $column_label,
        private readonly Collection $sessions,
        private readonly string $timezone,
    ) {}

    public function title(): string
    {
        // Excel worksheet titles are capped at 31 characters and cannot contain \ / ? * [ ] :
        $title = trim(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $this->column_label), 0, 31));

        return $title !== '' ? $title : 'Time Tracking';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return ['Item', 'Person', 'Date', 'Start time', 'End time', 'Duration', 'Hours', 'Source', 'Edited'];
    }

    /**
     * @return array<int, array<int, string|float>>
     */
    public function array(): array
    {
        $rows = $this->sessions->map(function (BoardItemTimeSession $session) {
            $started_at = $session->started_at->copy()->setTimezone($this->timezone);
            $ended_at = $session->ended_at->copy()->setTimezone($this->timezone);

            return [
                $this->item_name,
                $session->user?->full_name ?? 'Unknown',
                $started_at->format('Y-m-d'),
                $started_at->format('g:i A'),
                $ended_at->format('g:i A'),
                self::formatDuration($session->duration_seconds),
                round($session->duration_seconds / 3600, 2),
                $session->source === BoardItemTimeSession::SOURCE_MANUAL ? 'Manual' : 'Timer',
                $session->edited_at !== null ? 'Yes' : 'No',
            ];
        })->all();

        $total = (int) $this->sessions->sum('duration_seconds');
        $rows[] = ['Total', '', '', '', '', self::formatDuration($total), round($total / 3600, 2), '', ''];

        return $rows;
    }

    public static function formatDuration(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
