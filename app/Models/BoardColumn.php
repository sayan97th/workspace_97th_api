<?php

namespace App\Models;

use App\Concerns\BelongsToBoardView;
use App\Services\Board\BoardDateAutoFiller;
use App\Services\Board\BoardPeopleAutoAssigner;
use App\Services\Board\MirrorColumnResolver;
use App\Support\FormulaReferences;
use App\Support\TonkPalette;
use Database\Factories\BoardColumnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A single column definition on one tab (`board_view_id`) of a board, e.g.
 * "Status" or "Assigned to". The column `type` drives how {@link BoardItemValue}
 * values are shaped and how the frontend renders/edits cells. Columns are
 * independent per tab — two tabs on the same board may define the same `key` —
 * and independent per {@link scope}: a root item's columns and a subitem's
 * columns are two separate sets (mirroring monday.com, where subitems live on
 * an implicit separate sub-board with their own columns), so the same `key`
 * may also be reused once per scope within a tab.
 *
 * @property int $id
 * @property int $board_id
 * @property int $board_view_id
 * @property string $key
 * @property string $label
 * @property string $type
 * @property string $scope
 * @property int $position
 * @property int $width
 * @property array<string, mixed>|null $config
 * @property array{user_ids?: array<int, int>, team_ids?: array<int, int>}|null $edit_restriction
 * @property array{user_ids?: array<int, int>, team_ids?: array<int, int>}|null $view_restriction
 * @property bool $hideable
 * @property bool $pinnable
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkspaceNavigationItem $board
 * @property-read BoardView $boardView
 * @property-read Collection<int, BoardItemValue> $values
 */
#[Fillable([
    'board_id',
    'board_view_id',
    'key',
    'label',
    'type',
    'scope',
    'position',
    'width',
    'config',
    'edit_restriction',
    'view_restriction',
    'hideable',
    'pinnable',
])]
class BoardColumn extends Model
{
    /** @use HasFactory<BoardColumnFactory> */
    use BelongsToBoardView, HasFactory;

    /** A column shown on the board's own (root) items. */
    public const SCOPE_ITEM = 'item';

    /** A column shown on subitems — a separate set from the parent item's own columns. */
    public const SCOPE_SUBITEM = 'subitem';

    public const TYPE_TEXT = 'text';

    public const TYPE_STATUS = 'status';

    /**
     * An array of user ids, stored as strings (`["12", "40"]`).
     * `config.auto_assign_creator` makes it start out with each new item's
     * creator, like a "Reporter" column, see {@see autoAssignsCreator()} and
     * {@see BoardPeopleAutoAssigner}. The cell stays editable.
     */
    public const TYPE_PEOPLE = 'people';

    /**
     * A single date, stored as `Y-m-d`, or `Y-m-d\TH:i` when a time is set.
     * `config.auto_fill` (`{enabled, include_time}`) makes it fill itself with
     * each new item's creation date, see {@see dateAutoFill()} and {@see BoardDateAutoFiller}.
     */
    public const TYPE_DATE = 'date';

    public const TYPE_TAGS = 'tags';

    /** A multi-select chip picker with no search box — like `TYPE_TAGS`, but each option is picked from the column's own fixed list rather than freely typed, and its cell picker has no search/"create new tag" affordance. */
    public const TYPE_DROPDOWN = 'dropdown';

    public const TYPE_NUMBER = 'number';

    public const TYPE_CHECKBOX = 'checkbox';

    /** Stores a `{start, end}` date-range value (both `YYYY-MM-DD`) — what the Gantt view's bars are actually driven by, mirroring monday.com's own Timeline column. */
    public const TYPE_TIMELINE = 'timeline';

    /**
     * Stores an array of predecessor item ids, drives the Gantt view's arrows. Like monday.com's
     * Dependency column it also schedules the item from them: `config.date_column_id` names the
     * Date or Timeline column it moves, `config.dependency_mode` how (see the `DEPENDENCY_MODE_*`
     * constants) and `config.use_working_days` whether lags count working days of the board's
     * calendar. Each link's type and lag live in {@see BoardItemDependencyLink}.
     */
    public const TYPE_DEPENDENCY = 'dependency';

    /** Dependent items keep their exact lag: they move whenever a predecessor's date moves, earlier or later. */
    public const DEPENDENCY_MODE_STRICT = 'strict';

    /** Dependent items only move later, when a predecessor's date would break their lag. */
    public const DEPENDENCY_MODE_FLEXIBLE = 'flexible';

    /** Links are shown only, no date ever moves. */
    public const DEPENDENCY_MODE_NONE = 'none';

    public const DEPENDENCY_MODES = [self::DEPENDENCY_MODE_STRICT, self::DEPENDENCY_MODE_FLEXIBLE, self::DEPENDENCY_MODE_NONE];

    /** A single-select colored pill styled as an outline badge (vs. Status's filled pill) — e.g. Priority. */
    public const TYPE_LABEL = 'label';

    /** A manually-set 0-100 percent value — distinct from the board's built-in Progress column, which is always computed from subitem/checkbox completion. */
    public const TYPE_PROGRESS = 'progress';

    /** A multi-line text value, rendered as a textarea instead of a single-line input. */
    public const TYPE_LONG_TEXT = 'long_text';

    public const TYPE_PHONE = 'phone';

    public const TYPE_EMAIL = 'email';

    /** A star rating from 0 up to the column's own scale (`config.rating_max`, 5 by default), set by clicking a star directly in the cell. */
    public const TYPE_RATING = 'rating';

    /** A Rating column's scale when `config.rating_max` is unset. */
    public const RATING_DEFAULT_MAX = 5;

    /** The largest scale a Rating column can be set to. */
    public const RATING_MAX_LIMIT = 10;

    /** The symbols a Rating column can draw its scale with (`config.rating_icon`). */
    public const RATING_ICONS = ['star', 'heart', 'thumbs_up', 'smiley'];

    /** A team "vote" button — the cell stores the array of user ids who voted, mirroring a People column's own array shape. */
    public const TYPE_VOTE = 'vote';

    /** A clickable URL with its own display text, stored as `{url, text}` — distinct from a plain Text column, which has no separate display label. */
    public const TYPE_LINK = 'link';

    /** One or more files or external links attached directly to this cell (not the item as a whole, see `BoardItemAttachment` for that), stored as an array of `{id, kind, file_name, url, mime_type, size_bytes}`, where `kind` is `file` or `link`. */
    public const TYPE_FILES = 'files';

    /** A start/stop timer, stored as `{seconds, running_since}` — `running_since` is the ISO timestamp the timer was last started, or null while stopped; the displayed duration is `seconds` plus elapsed time since `running_since` when running. */
    public const TYPE_TIME_TRACKING = 'time_tracking';

    /** A read-only sequential number assigned once, server-side, when the item is created — mirrors monday.com's "Item ID" column. Never editable from the cell. */
    public const TYPE_AUTO_NUMBER = 'auto_number';

    /** A read-only value computed from other columns on the same item by the expression in `config.expression` (columns referenced by id, `{#12}`, see {@see FormulaReferences}). Older columns still carry `config.operation` (`sum`/`subtract`/`multiply`/`divide`/`concat`) applied to `config.source_column_ids`, which the frontend converts to an expression when it reads them. Never stores a {@see BoardItemValue} of its own; evaluated by the client on every render. */
    public const TYPE_FORMULA = 'formula';

    /** Links this item to one or more items on a *different* board (`config.linked_board_id`), stored as an array of that board's item ids, mirroring `TYPE_DEPENDENCY`'s value shape but cross-board. The prerequisite a `TYPE_MIRROR` column reads through. */
    public const TYPE_CONNECT_BOARD = 'connect_board';

    /** A read-only value mirrored from the item(s) a `TYPE_CONNECT_BOARD` column (`config.source_column_id`) links to, reading `config.mirrored_column_id` off the linked board. Never stores a {@see BoardItemValue} of its own; resolved by {@see MirrorColumnResolver}. */
    public const TYPE_MIRROR = 'mirror';

    /** A per-item checklist of sub-tasks, stored as an array of `{id, text, is_done}`, distinct from {@see BoardItemChecklistItem}, which is one fixed checklist per item shown in its drawer, not a column an item can have several of. */
    public const TYPE_CHECKLIST = 'checklist';

    /** A clickable button (`config.label`, `config.color`) that stores no value, pressing it fires the `button_clicked` automations watching it. */
    public const TYPE_BUTTON = 'button';

    /** A small rich doc owned by one cell, stored in the cell as `{title, content}` (editor JSON, like a board Doc). */
    public const TYPE_DOC = 'doc';

    /** A time zone (IANA name, e.g. "Europe/Madrid"), the cell shows that zone's current time. */
    public const TYPE_WORLD_CLOCK = 'world_clock';

    /** A free form address, the cell links it to a map. */
    public const TYPE_LOCATION = 'location';

    /** Read only, the item's creator and creation date. Never stores a value. */
    public const TYPE_CREATION_LOG = 'creation_log';

    /** Read only, who last changed the item and when. Never stores a value. */
    public const TYPE_LAST_UPDATED = 'last_updated';

    /** Read only, the item's position in its group (1, 2, 3...), unlike `TYPE_AUTO_NUMBER`'s fixed id. Never stores a value. */
    public const TYPE_ITEM_NUMBER = 'item_number';

    /** A week, stored as the `Y-m-d` date of its Monday. */
    public const TYPE_WEEK = 'week';

    /** A country, stored as its ISO 3166 alpha 2 code (e.g. "MX"). */
    public const TYPE_COUNTRY = 'country';

    /** A color, stored as a `#rrggbb` hex string. */
    public const TYPE_COLOR_PICKER = 'color_picker';

    /** A time of day, stored as `H:i` (24 hour, e.g. "14:30"). */
    public const TYPE_HOUR = 'hour';

    /**
     * Read only, the share of the item's Status columns marked "Done", drawn as a battery. Never stores a value.
     * `config.progress_columns` may pick some Status columns and weigh each one (`column_id`, `weight` in percent).
     */
    public const TYPE_PROGRESS_TRACKING = 'progress_tracking';

    /**
     * How a Date, Creation log or Last updated column may show its dates (`config.date_display.format`).
     * `auto` is each type's own default. Display only, a stored date never changes with it.
     *
     * @var array<int, string>
     */
    public const DATE_DISPLAY_FORMATS = ['auto', 'month_day_year', 'day_month_year', 'weekday_month_day', 'month_day', 'us_numeric', 'eu_numeric', 'iso'];

    /**
     * Column types whose value is computed rather than written by a user (or, for a button, never
     * stored at all), so no edit can ever "change" them and they are not offered to a
     * `column_changed` automation.
     *
     * @var array<int, string>
     */
    public const READ_ONLY_TYPES = [
        self::TYPE_FORMULA, self::TYPE_MIRROR, self::TYPE_AUTO_NUMBER, self::TYPE_BUTTON,
        self::TYPE_CREATION_LOG, self::TYPE_LAST_UPDATED, self::TYPE_ITEM_NUMBER, self::TYPE_PROGRESS_TRACKING,
    ];

    /**
     * Every column type a board can hold, in the order the API validates them.
     *
     * @var array<int, string>
     */
    public const TYPES = [
        self::TYPE_TEXT, self::TYPE_STATUS, self::TYPE_PEOPLE, self::TYPE_DATE, self::TYPE_TAGS, self::TYPE_DROPDOWN,
        self::TYPE_NUMBER, self::TYPE_CHECKBOX, self::TYPE_TIMELINE, self::TYPE_DEPENDENCY, self::TYPE_LABEL,
        self::TYPE_PROGRESS, self::TYPE_LONG_TEXT, self::TYPE_PHONE, self::TYPE_EMAIL, self::TYPE_RATING, self::TYPE_VOTE,
        self::TYPE_LINK, self::TYPE_FILES, self::TYPE_TIME_TRACKING, self::TYPE_AUTO_NUMBER, self::TYPE_FORMULA,
        self::TYPE_CONNECT_BOARD, self::TYPE_MIRROR, self::TYPE_CHECKLIST, self::TYPE_BUTTON, self::TYPE_DOC,
        self::TYPE_WORLD_CLOCK, self::TYPE_LOCATION, self::TYPE_CREATION_LOG, self::TYPE_LAST_UPDATED,
        self::TYPE_ITEM_NUMBER, self::TYPE_WEEK, self::TYPE_COUNTRY, self::TYPE_COLOR_PICKER, self::TYPE_HOUR,
        self::TYPE_PROGRESS_TRACKING,
    ];

    /**
     * A Dependency column's scheduling mode. A column saved before modes existed has none and
     * keeps its old behavior, links only.
     */
    public function dependencyMode(): string
    {
        $mode = $this->config['dependency_mode'] ?? null;

        return in_array($mode, self::DEPENDENCY_MODES, true) ? $mode : self::DEPENDENCY_MODE_NONE;
    }

    /**
     * A Date column's auto fill settings. A column saved before auto fill
     * existed has none and is off. The time is included unless turned off.
     *
     * @return array{enabled: bool, include_time: bool}
     */
    public function dateAutoFill(): array
    {
        $auto_fill = is_array($this->config['auto_fill'] ?? null) ? $this->config['auto_fill'] : [];

        return [
            'enabled' => $this->type === self::TYPE_DATE && ($auto_fill['enabled'] ?? false) === true,
            'include_time' => ($auto_fill['include_time'] ?? true) !== false,
        ];
    }

    /**
     * A Date or Timeline column's Deadline mode (monday's "Set as deadline"): the countdown pie,
     * overdue alert and done check next to each date (a Timeline's end date is its deadline).
     * A column saved before the setting existed is off.
     *
     * The optional People column names who owns each deadline.
     *
     * @return array{enabled: bool, status_column_id: int|null, people_column_id: int|null, done_label_ids: array<int, string>}
     */
    public function dateDeadline(): array
    {
        $deadline = is_array($this->config['deadline'] ?? null) ? $this->config['deadline'] : [];
        $status_column_id = $deadline['status_column_id'] ?? null;
        $people_column_id = $deadline['people_column_id'] ?? null;

        return [
            'enabled' => in_array($this->type, [self::TYPE_DATE, self::TYPE_TIMELINE], true) && ($deadline['enabled'] ?? false) === true,
            'status_column_id' => is_numeric($status_column_id) ? (int) $status_column_id : null,
            'people_column_id' => is_numeric($people_column_id) ? (int) $people_column_id : null,
            'done_label_ids' => array_values(array_map('strval', array_filter((array) ($deadline['done_label_ids'] ?? []), 'is_scalar'))),
        ];
    }

    /**
     * Whether a People column assigns each new item's creator (the column
     * gallery's "Reporter"). A column saved before the setting existed is off.
     */
    public function autoAssignsCreator(): bool
    {
        return $this->type === self::TYPE_PEOPLE && ($this->config['auto_assign_creator'] ?? false) === true;
    }

    /**
     * A Rating column's scale, the highest value one of its cells can hold.
     */
    public function ratingMax(): int
    {
        $max = $this->config['rating_max'] ?? null;

        return is_numeric($max) ? max(1, min(self::RATING_MAX_LIMIT, (int) $max)) : self::RATING_DEFAULT_MAX;
    }

    /**
     * The Date or Timeline column a Dependency column schedules, when it names one.
     */
    public function dependencyDateColumnId(): ?int
    {
        $id = $this->config['date_column_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The board (navigation leaf) this column belongs to.
     *
     * @return BelongsTo<WorkspaceNavigationItem, $this>
     */
    public function board(): BelongsTo
    {
        return $this->belongsTo(WorkspaceNavigationItem::class, 'board_id');
    }

    /**
     * The tab (view) this column belongs to.
     *
     * @return BelongsTo<BoardView, $this>
     */
    public function boardView(): BelongsTo
    {
        return $this->belongsTo(BoardView::class, 'board_view_id');
    }

    /**
     * Every item's value stored against this column.
     *
     * @return HasMany<BoardItemValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(BoardItemValue::class, 'column_id');
    }

    /** Column types whose `config.options[].color` are labels drawn in a color. */
    public const LABEL_OPTION_TYPES = [self::TYPE_STATUS, self::TYPE_LABEL, self::TYPE_DROPDOWN, self::TYPE_TAGS];

    /**
     * Labels default to Tonk's palette and may also carry a custom color picked in
     * the app: whatever path saves a column with options (the column menu, Edit
     * Labels, imports, automations), old palette and monday.com option colors move
     * to their {@see TonkPalette} pair first, custom hex colors are kept. Any type is covered, not only
     * {@see LABEL_OPTION_TYPES}, because a column changed to People or Text keeps
     * its options and shows them again when it is changed back.
     */
    protected static function booted(): void
    {
        static::saving(function (BoardColumn $column) {
            if (! $column->isDirty('config') && ! $column->isDirty('type')) {
                return;
            }
            $config = $column->config;
            if (! is_array($config) || ! is_array($config['options'] ?? null)) {
                return;
            }
            $config['options'] = TonkPalette::snapLegacyOptionColors($config['options']);
            $column->config = $config;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'config' => 'array',
            'edit_restriction' => 'array',
            'view_restriction' => 'array',
            'position' => 'integer',
            'width' => 'integer',
            'hideable' => 'boolean',
            'pinnable' => 'boolean',
        ];
    }
}
