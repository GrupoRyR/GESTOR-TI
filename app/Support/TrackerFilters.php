<?php

namespace App\Support;

use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The search, filters and view of the tracker page, read from the query
 * string. Anything unknown, malformed or of the wrong type falls back to the
 * default; the page never fails because of a query parameter.
 */
final readonly class TrackerFilters
{
    public const VIEW_LIST = 'list';

    public const VIEW_BOARD = 'board';

    public const PRIORITY_ANY = 'any';

    public const PRIORITY_RANKED = 'ranked';

    public const PRIORITY_UNRANKED = 'unranked';

    private const MAX_SEARCH_LENGTH = 100;

    /** Escape character for LIKE; chosen because it needs no escaping inside an SQL string. */
    private const LIKE_ESCAPE = '!';

    public function __construct(
        public string $search = '',
        public ?CompanyScope $company = null,
        /** `any`, `ranked`, `unranked` or a PriorityTier value. */
        public string $priority = self::PRIORITY_ANY,
        public ?AppStatus $status = null,
        public string $view = self::VIEW_LIST,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $query = $request->query();
        // Only well-formed UTF-8 strings count; arrays and broken bytes are ignored.
        $text = fn (string $key): ?string => is_string($query[$key] ?? null) && mb_check_encoding($query[$key], 'UTF-8')
            ? $query[$key]
            : null;

        $priority = $text('priority');
        $knownPriority = in_array($priority, [self::PRIORITY_RANKED, self::PRIORITY_UNRANKED], true)
            || ($priority !== null && PriorityTier::tryFrom($priority) !== null);

        return new self(
            search: trim(mb_substr($text('q') ?? '', 0, self::MAX_SEARCH_LENGTH)),
            company: ($value = $text('company')) !== null ? CompanyScope::tryFrom($value) : null,
            priority: $knownPriority ? $priority : self::PRIORITY_ANY,
            status: ($value = $text('status')) !== null ? AppStatus::tryFrom($value) : null,
            view: $text('view') === self::VIEW_BOARD ? self::VIEW_BOARD : self::VIEW_LIST,
        );
    }

    /**
     * @param  Builder<TrackedApp>  $query
     * @return Builder<TrackedApp>
     */
    public function apply(Builder $query): Builder
    {
        if ($this->search !== '') {
            $like = '%'.self::escapeLike($this->search).'%';
            $escape = " escape '".self::LIKE_ESCAPE."'";

            $query->where(fn (Builder $w) => $w
                ->whereRaw('code like ?'.$escape, [$like])
                ->orWhereRaw('name like ?'.$escape, [$like])
                ->orWhereRaw('description like ?'.$escape, [$like]));
        }

        if ($this->company !== null) {
            $query->where('company_scope', $this->company->value);
        }

        match ($this->priority) {
            self::PRIORITY_ANY => null,
            self::PRIORITY_RANKED => $query->whereNotNull('priority_rank'),
            self::PRIORITY_UNRANKED => $query->whereNull('priority_rank'),
            default => $query->where('priority_tier', $this->priority),
        };

        if ($this->status !== null) {
            $query->where('status', $this->status->value);
        }

        return $query;
    }

    /** True when a search or a filter narrows the list (the view does not count). */
    public function isActive(): bool
    {
        return $this->search !== '' || $this->company !== null
            || $this->priority !== self::PRIORITY_ANY || $this->status !== null;
    }

    /**
     * How many of the filters inside the "Filtros" disclosure (company, priority, status) are applied. The
     * search term sits outside it, so it does not count.
     */
    public function foldedCount(): int
    {
        return ($this->company !== null ? 1 : 0)
            + ($this->priority !== self::PRIORITY_ANY ? 1 : 0)
            + ($this->status !== null ? 1 : 0);
    }

    /**
     * The query of an indicator tile: the page's own filters and view with one filter switched on, or off
     * when it is already the current one (pressing the tile again clears it).
     *
     * @return array<string, string>
     */
    public function toggledQuery(string $filter, string $value): array
    {
        $current = match ($filter) {
            'status' => $this->status?->value,
            'priority' => $this->priority,
            default => null,
        };

        $query = $this->toQuery([$filter]);

        return $current === $value ? $query : [...$query, $filter => $value];
    }

    /**
     * Query string parameters that rebuild this state, defaults left out.
     *
     * @param  list<string>  $without  filters to drop: q, company, priority, status
     * @return array<string, string>
     */
    public function toQuery(array $without = [], ?string $view = null): array
    {
        $view ??= $this->view;

        return array_filter([
            'q' => $this->search !== '' ? $this->search : null,
            'company' => $this->company?->value,
            'priority' => $this->priority !== self::PRIORITY_ANY ? $this->priority : null,
            'status' => $this->status?->value,
            'view' => $view === self::VIEW_BOARD ? self::VIEW_BOARD : null,
        ], fn ($value, $key) => $value !== null && ! in_array($key, $without, true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The active filters as chips, each with the query that removes only it.
     *
     * @return list<array{label: string, query: array<string, string>}>
     */
    public function chips(): array
    {
        $chips = [];

        if ($this->search !== '') {
            $chips[] = ['label' => 'Búsqueda: «'.$this->search.'»', 'query' => $this->toQuery(['q'])];
        }
        if ($this->company !== null) {
            $chips[] = ['label' => 'Empresa: '.$this->company->label(), 'query' => $this->toQuery(['company'])];
        }
        if ($this->priority !== self::PRIORITY_ANY) {
            $chips[] = ['label' => 'Prioridad: '.self::priorityLabel($this->priority), 'query' => $this->toQuery(['priority'])];
        }
        if ($this->status !== null) {
            $chips[] = ['label' => 'Estado: '.$this->status->label(), 'query' => $this->toQuery(['status'])];
        }

        return $chips;
    }

    /**
     * Options of the priority select: value => Spanish label.
     *
     * @return array<string, string>
     */
    public static function priorityOptions(): array
    {
        $options = [
            self::PRIORITY_ANY => 'Toda prioridad',
            self::PRIORITY_RANKED => 'Con prioridad',
            self::PRIORITY_UNRANKED => 'Sin priorizar',
        ];
        foreach (PriorityTier::cases() as $tier) {
            $options[$tier->value] = $tier->label();
        }

        return $options;
    }

    private static function priorityLabel(string $priority): string
    {
        return self::priorityOptions()[$priority] ?? $priority;
    }

    /** Makes %, _ and the escape character itself literal inside a LIKE pattern. */
    private static function escapeLike(string $term): string
    {
        return str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
            $term,
        );
    }
}
