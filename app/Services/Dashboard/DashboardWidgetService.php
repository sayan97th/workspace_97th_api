<?php

namespace App\Services\Dashboard;

use App\Enums\BoardViewType;
use App\Models\BoardView;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardChartConfigService;
use App\Support\TonkPalette;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard widgets, like monday.com's "Add widget": cards laid out on a 12 column grid,
 * each reading the dashboard's connected boards its own way (chart, numbers, battery,
 * calendar, gantt, files gallery, table) or showing its own content (text, countdown, clock).
 *
 * A widget only stores its title, where it sits (`layout`) and how it reads the boards
 * (`settings`), never a copy of board data, so it always shows what the boards hold now.
 *
 * Widgets live on a dashboard leaf ({@see WorkspaceNavigationItem}, `view_key = dashboard`)
 * or on a board's Dashboard or Chart tab ({@see BoardView}, `view_type = dashboard|chart`). Both expose
 * `dashboardWidgets()`, so every method below works for either.
 */
class DashboardWidgetService
{
    /** monday.com caps a dashboard at 30 widgets. */
    public const MAX_WIDGETS = 30;

    /** Columns of the dashboard grid. */
    public const GRID_COLUMNS = 12;

    public const MIN_HEIGHT = 2;

    public const MAX_HEIGHT = 40;

    /** How big a widget's saved settings may get, in bytes of JSON (a Text widget's note is the largest). */
    public const MAX_SETTINGS_BYTES = 20000;

    /**
     * Every widget kind, with the title and size a new one gets.
     *
     * @var array<string, array{title: string, w: int, h: int}>
     */
    public const KINDS = [
        'chart' => ['title' => 'Chart', 'w' => 6, 'h' => 8],
        'numbers' => ['title' => 'Numbers', 'w' => 3, 'h' => 4],
        'battery' => ['title' => 'Battery', 'w' => 6, 'h' => 5],
        'calendar' => ['title' => 'Calendar', 'w' => 12, 'h' => 10],
        'gantt' => ['title' => 'Gantt', 'w' => 12, 'h' => 9],
        'files_gallery' => ['title' => 'Files Gallery', 'w' => 6, 'h' => 9],
        'table' => ['title' => 'Table', 'w' => 12, 'h' => 12],
        'text' => ['title' => 'Text', 'w' => 4, 'h' => 5],
        'countdown' => ['title' => 'Countdown', 'w' => 4, 'h' => 5],
        'clock' => ['title' => 'World clock', 'w' => 4, 'h' => 5],
    ];

    /**
     * The dashboard's widgets. The first time a dashboard is opened it gets a Table widget,
     * so the boards it connects show right away, the way the dashboard looked before widgets.
     *
     * @return array<int, array<string, mixed>>
     */
    public function widgets(WorkspaceNavigationItem|BoardView $dashboard, ?User $user = null): array
    {
        $this->seedDefaultWidgets($dashboard, $user);

        return $dashboard->dashboardWidgets()->get()->map(fn (DashboardWidget $widget) => $widget->toPayload())->all();
    }

    /**
     * Adds a widget at the bottom of the grid (or where `$layout` puts it).
     *
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $layout
     */
    public function create(WorkspaceNavigationItem|BoardView $dashboard, User $user, string $kind, ?string $title, ?array $settings, ?array $layout): DashboardWidget
    {
        $this->ensureRoomForAnother($dashboard);
        $defaults = self::KINDS[$kind];

        return $dashboard->dashboardWidgets()->create([
            'kind' => $kind,
            'title' => $this->normalizeTitle($title) ?? $defaults['title'],
            'layout' => $this->normalizeLayout($layout ?? [
                'x' => 0,
                'y' => $this->bottomRow($dashboard),
                'w' => $defaults['w'],
                'h' => $defaults['h'],
            ]),
            'settings' => $this->normalizeSettings($settings ?? []),
            'created_by_id' => $user->id,
        ]);
    }

    /**
     * Renames a widget, replaces its settings or moves it.
     *
     * @param  array{title?: string|null, settings?: array<string, mixed>|null, layout?: array<string, mixed>|null}  $changes
     */
    public function update(DashboardWidget $widget, array $changes): DashboardWidget
    {
        $attributes = [];

        if (array_key_exists('title', $changes)) {
            $attributes['title'] = $this->normalizeTitle($changes['title']) ?? self::KINDS[$widget->kind]['title'] ?? 'Widget';
        }
        if (array_key_exists('settings', $changes) && $changes['settings'] !== null) {
            $attributes['settings'] = $this->normalizeSettings($changes['settings']);
        }
        if (array_key_exists('layout', $changes) && $changes['layout'] !== null) {
            $attributes['layout'] = $this->normalizeLayout($changes['layout']);
        }

        $widget->update($attributes);

        return $widget->refresh();
    }

    /**
     * "Duplicate": a copy right under the original, with " (copy)" after its title.
     */
    public function duplicate(WorkspaceNavigationItem|BoardView $dashboard, DashboardWidget $widget, User $user): DashboardWidget
    {
        $this->ensureRoomForAnother($dashboard);
        $layout = $widget->layout;

        return $dashboard->dashboardWidgets()->create([
            'kind' => $widget->kind,
            'title' => mb_substr($widget->title.' (copy)', 0, 120),
            'layout' => $this->normalizeLayout([...$layout, 'y' => (int) $layout['y'] + (int) $layout['h']]),
            'settings' => $widget->settings,
            'created_by_id' => $user->id,
        ]);
    }

    /**
     * Saves where every widget sits after a drag or a resize, in one write.
     *
     * @param  array<int, array{id: int, x: int, y: int, w: int, h: int}>  $layouts
     * @return array<int, array<string, mixed>>
     */
    public function saveLayout(WorkspaceNavigationItem|BoardView $dashboard, array $layouts): array
    {
        $widgets = $dashboard->dashboardWidgets()->get()->keyBy('id');

        DB::transaction(function () use ($widgets, $layouts) {
            foreach ($layouts as $entry) {
                $widget = $widgets->get((int) $entry['id']);
                if ($widget === null) {
                    continue;
                }

                $layout = $this->normalizeLayout($entry);
                if ($layout !== $widget->layout) {
                    $widget->update(['layout' => $layout]);
                }
            }
        });

        return $dashboard->dashboardWidgets()->get()->map(fn (DashboardWidget $widget) => $widget->toPayload())->all();
    }

    /**
     * Keeps a layout on the grid: inside the 12 columns, at least 1 wide and 2 tall.
     *
     * @param  array<string, mixed>  $layout
     * @return array{x: int, y: int, w: int, h: int}
     */
    public function normalizeLayout(array $layout): array
    {
        $w = max(1, min(self::GRID_COLUMNS, (int) ($layout['w'] ?? 4)));
        $x = max(0, min(self::GRID_COLUMNS - $w, (int) ($layout['x'] ?? 0)));

        return [
            'x' => $x,
            'y' => max(0, min(10000, (int) ($layout['y'] ?? 0))),
            'w' => $w,
            'h' => max(self::MIN_HEIGHT, min(self::MAX_HEIGHT, (int) ($layout['h'] ?? 4))),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function normalizeSettings(array $settings): array
    {
        if (strlen((string) json_encode($settings)) > self::MAX_SETTINGS_BYTES) {
            throw ValidationException::withMessages([
                'settings' => ['These widget settings are too large.'],
            ]);
        }

        return $settings;
    }

    private function normalizeTitle(?string $title): ?string
    {
        $title = trim((string) $title);

        return $title === '' ? null : mb_substr($title, 0, 120);
    }

    private function bottomRow(WorkspaceNavigationItem|BoardView $dashboard): int
    {
        return (int) $dashboard->dashboardWidgets()->get()
            ->map(fn (DashboardWidget $widget) => (int) $widget->layout['y'] + (int) $widget->layout['h'])
            ->max();
    }

    private function ensureRoomForAnother(WorkspaceNavigationItem|BoardView $dashboard): void
    {
        if ($dashboard->dashboardWidgets()->count() >= self::MAX_WIDGETS) {
            throw ValidationException::withMessages([
                'kind' => ['A dashboard can have up to '.self::MAX_WIDGETS.' widgets.'],
            ]);
        }
    }

    /**
     * Runs once per dashboard. A dashboard leaf gets a Table widget showing its connected
     * boards; a board's Dashboard tab gets a small overview of that board (Numbers, Battery
     * and a Chart), like monday.com's starter widgets. A dashboard whose owner deleted every
     * widget stays empty, the flag lives in `dashboard_settings` / `dashboard_config`.
     */
    private function seedDefaultWidgets(WorkspaceNavigationItem|BoardView $dashboard, ?User $user): void
    {
        $settings = $this->ownerSettings($dashboard);
        if (! empty($settings['widgets_seeded'])) {
            return;
        }

        DB::transaction(function () use ($dashboard, $settings, $user) {
            if (! $dashboard->dashboardWidgets()->exists()) {
                foreach ($this->starterWidgets($dashboard) as $starter) {
                    $dashboard->dashboardWidgets()->create([...$starter, 'created_by_id' => $user?->id]);
                }
            }

            // A Chart tab saved before widgets keeps the filter it opened with.
            $chart_filter = $dashboard instanceof BoardView && $dashboard->view_type === BoardViewType::Chart->value && ! isset($settings['board_filters'])
                ? ($dashboard->chart_config['filter'] ?? null)
                : null;

            $this->saveOwnerSettings($dashboard, [...$settings, ...(is_array($chart_filter) ? $chart_filter : []), 'widgets_seeded' => true]);
        });
    }

    /**
     * @return array<int, array{kind: string, title: string, layout: array{x: int, y: int, w: int, h: int}, settings: array<string, mixed>}>
     */
    private function starterWidgets(WorkspaceNavigationItem|BoardView $dashboard): array
    {
        if ($dashboard instanceof WorkspaceNavigationItem) {
            return [[
                'kind' => 'table',
                'title' => 'Table',
                'layout' => ['x' => 0, 'y' => 0, 'w' => self::GRID_COLUMNS, 'h' => self::KINDS['table']['h']],
                'settings' => [],
            ]];
        }

        if ($dashboard->view_type === BoardViewType::Chart->value) {
            // monday's Chart view: a widgets view that starts with one full width Chart widget.
            return [[
                'kind' => 'chart',
                'title' => 'Chart',
                'layout' => ['x' => 0, 'y' => 0, 'w' => self::GRID_COLUMNS, 'h' => 12],
                'settings' => BoardChartConfigService::starterWidgetSettings($dashboard),
            ]];
        }

        return [
            [
                'kind' => 'numbers',
                'title' => 'Total items',
                'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5],
                'settings' => ['aggregate' => 'count', 'unit_position' => 'left', 'decimals' => 0, 'accent' => TonkPalette::BLUE],
            ],
            [
                'kind' => 'battery',
                'title' => 'Progress',
                'layout' => ['x' => 4, 'y' => 0, 'w' => 8, 'h' => 5],
                'settings' => [],
            ],
            [
                'kind' => 'chart',
                'title' => 'Items by status',
                'layout' => ['x' => 0, 'y' => 5, 'w' => self::GRID_COLUMNS, 'h' => self::KINDS['chart']['h']],
                'settings' => ['chart_type' => 'bar', 'aggregate' => 'count', 'date_bucket' => 'month', 'show_labels' => true],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function ownerSettings(WorkspaceNavigationItem|BoardView $dashboard): array
    {
        return ($dashboard instanceof BoardView ? $dashboard->dashboard_config : $dashboard->dashboard_settings) ?? [];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function saveOwnerSettings(WorkspaceNavigationItem|BoardView $dashboard, array $settings): void
    {
        $dashboard->update($dashboard instanceof BoardView ? ['dashboard_config' => $settings] : ['dashboard_settings' => $settings]);
    }
}
