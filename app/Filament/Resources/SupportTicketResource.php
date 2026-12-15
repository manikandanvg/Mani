<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\SupportDesk;
use App\Filament\Resources\SupportTicketResource\Pages;
use App\Filament\Resources\SupportTicketResource\RelationManagers\RepliesRelationManager;
use App\Models\Member;
use App\Models\SupportTicket;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Navigation\NavigationItem;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Support-desk tickets (board spec 2026-08-09). One table, TWO sidebar entries —
 * "Open Tickets" and "Closed Tickets" — via getNavigationItems(). Visible to
 * head-office and support staff (SupportDesk); dealers use chat/phone instead.
 */
class SupportTicketResource extends BaseResource
{
    protected static ?string $model = SupportTicket::class;

    /**
     * Board 2026-08-11: tickets serve DEALERS too — a distributor raises and follows
     * tickets for their own branch; HQ and support staff see everything. Dealer
     * queries are branch-scoped below; closing stays an HQ/support action.
     */
    public static function canViewAny(): bool
    {
        return auth()->check();
    }

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return auth()->check();
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();
        $u = auth()->user();

        if ($u && method_exists($u, 'isDistributor') && $u->isDistributor() && $u->branch_id) {
            $query->where(fn ($w) => $w
                ->where('branch_id', $u->branch_id)
                ->orWhere('opened_by', $u->id));
        }

        return $query;
    }

    protected static ?string $navigationGroup = 'Support & Track';

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    /** Is the viewer a dealer login (raises / follows its own tickets)? */
    public static function forDealer(): bool
    {
        return (bool) auth()->user()?->isDistributor();
    }

    /**
     * Board 2026-11-15: "Open Tickets" / "Closed Tickets" are the DEALER's two entries. Head
     * Office and the support desk get ONE entry — "Distributors Ticket" — and switch between
     * open and closed with the tabs on the page.
     */
    public static function getNavigationItems(): array
    {
        $visible = fn (): bool => static::shouldRegisterNavigation();

        if (! static::forDealer()) {
            return [
                NavigationItem::make(__('Distributors Ticket'))
                    ->group(static::getNavigationGroup())
                    ->icon('heroicon-o-ticket')
                    ->sort(1)
                    ->url(static::getUrl('index'))
                    ->badge(fn () => \App\Filament\Resources\WalletWithdrawalResource::isHq() && ($n = SupportTicket::where('status', 'open')->count()) > 0 ? (string) $n : null)
                    ->isActiveWhen(fn (): bool => request()->routeIs(static::getRouteBaseName() . '.*'))
                    ->visible($visible),
            ];
        }

        return [
            NavigationItem::make(__('Open Tickets'))
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-ticket')
                ->sort(1)
                ->url(static::getUrl('index', ['activeTab' => 'open']))
                ->badge(fn () => ($n = static::getEloquentQuery()->where('status', 'open')->count()) > 0 ? (string) $n : null)
                ->isActiveWhen(fn (): bool => request()->routeIs(static::getRouteBaseName() . '.*')
                    && request()->query('activeTab', 'open') !== 'closed')
                ->visible($visible),
            NavigationItem::make(__('Closed Tickets'))
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-check-badge')
                ->sort(2)
                ->url(static::getUrl('index', ['activeTab' => 'closed']))
                ->isActiveWhen(fn (): bool => request()->routeIs(static::getRouteBaseName() . '.*')
                    && request()->query('activeTab') === 'closed')
                ->visible($visible),
        ];
    }

    /**
     * Is the list narrowed by a search or a filter? A merged list (tickets: one line per branch,
     * chats: one line per phone number) lists every row again while it is, so nothing that
     * matches is hidden behind another row. $ignore = filters that do not count.
     */
    public static function tableNarrowed(mixed $livewire, array $ignore = []): bool
    {
        return filled($livewire->tableSearch ?? null)
            || static::anyFilled($livewire->tableColumnSearches ?? [])
            || static::anyFilled(\Illuminate\Support\Arr::except((array) ($livewire->tableFilters ?? []), $ignore));
    }

    /** Is anything set, at any depth (a filter's state is nested arrays)? */
    protected static function anyFilled(mixed $value): bool
    {
        return is_array($value)
            ? collect($value)->contains(fn ($v) => static::anyFilled($v))
            : filled($value) && $value !== false;
    }

    /**
     * User 2026-12-12: Head Office's list is merged BY BRANCH — the tickets of one branch are ONE
     * line (its newest ticket of the tab), and the popup reads all of them, past ticket numbers
     * included, as one conversation. Nothing is removed: every ticket keeps its own number, files
     * and open / closed state. A dealer's list is its own branch already and stays as it was.
     * Board 2026-12-15: a settlement / cancel request is never merged — it always has its own line.
     */
    public static function onePerBranch(\Illuminate\Database\Eloquent\Builder $query, string $status, mixed $livewire): \Illuminate\Database\Eloquent\Builder
    {
        if (static::forDealer() || static::tableNarrowed($livewire)) {
            return $query;
        }

        $alone = SupportTicket::UNMERGED;
        $marks = implode(',', array_fill(0, count($alone), '?'));

        return $query->where(fn ($w) => $w->whereNull('support_tickets.branch_id')
            ->orWhereIn('support_tickets.category', $alone)
            ->orWhereRaw('support_tickets.id = (select max(t2.id) from support_tickets t2 where t2.branch_id = support_tickets.branch_id and t2.status = ?'
                . " and (t2.category is null or t2.category not in ({$marks})))", [$status, ...$alone]));
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\TextInput::make('subject')->required()->maxLength(200)->columnSpanFull(),
                Forms\Components\Select::make('category')->options(SupportTicket::CATEGORIES)->native(false)->required()
                    ->helperText('To cancel a bill or a contract choose "Cancel Invoice/Contract"; for a settlement choose "Settlements" — and give the bill / contract number in the subject.'),
                Forms\Components\Select::make('priority')->options(SupportTicket::PRIORITIES)
                    ->default('medium')->required()->native(false),
                Forms\Components\Select::make('member_id')->label('Distributor')
                    // Board 2026-12-09: EVERY distributor is offered — an expired one, or one of
                    // another branch, was not found before (the list was the dealer's own branch only).
                    ->getSearchResultsUsing(fn (string $search) => Member::query()
                        ->where(fn ($w) => $w->where('member_code', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%"))
                        ->limit(25)->pluck('name', 'id')
                        ->map(fn ($name, $id) => Member::find($id)?->member_code . ' — ' . $name))
                    ->getOptionLabelUsing(fn ($value) => ($m = Member::find($value)) ? "{$m->member_code} — {$m->name}" : null)
                    ->searchable()->preload(false)
                    // User 2026-12-08: a ticket is always raised FOR a distributor. Tickets from
                    // before the rule (no distributor) can still have their details edited.
                    ->required(fn (string $operation, ?SupportTicket $record) => $operation === 'create' || filled($record?->member_id))
                    ->validationMessages(['required' => 'Choose the distributor this ticket is for.']),
                Forms\Components\Select::make('branch_id')->relationship('branch', 'name')->native(false)
                    ->getOptionLabelFromRecordUsing(fn (\App\Models\Branch $record) => $record->pickLabel())
                    ->searchable(['name', 'incharge', 'city', 'phone'])
                    ->default(fn () => auth()->user()?->isDistributor() ? auth()->user()->branch_id : null)
                    ->disabled(fn () => (bool) auth()->user()?->isDistributor())
                    ->dehydrated(),
                Forms\Components\Select::make('assigned_to')->label('Assigned to')
                    ->visible(fn () => ! auth()->user()?->isDistributor())
                    ->relationship(
                        'assignee',
                        'name',
                        fn ($query) => $query->whereHas('roles', fn ($q) => $q->whereIn('name', ['support', 'admin', 'super_admin']))
                    )
                    ->native(false),
            ]),
            // Board phase 2 (2026-08-28): a ticket cannot be raised without at least one
            // photo / file. Private disk; served through /admin/ticket-attachments (auth).
            Forms\Components\Section::make('Attachments')
                ->description('Attach a photo or file that shows the issue — required to submit the ticket.')
                ->schema([
                    Forms\Components\FileUpload::make('attachments')
                        ->label('Photo / files')
                        ->multiple()
                        ->disk('local')
                        ->directory('ticket-attachments')
                        ->visibility('private')
                        ->maxSize(10240)
                        ->maxFiles(5)
                        ->acceptedFileTypes(['image/*', 'application/pdf', 'video/mp4', 'audio/*', 'text/plain',
                            'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->required()
                        ->validationMessages(['required' => 'Attach at least one photo or file to submit the ticket.'])
                        ->downloadable(false)
                        ->openable(false)
                        ->reorderable()
                        ->appendFiles()
                        ->columnSpanFull(),
                    Forms\Components\Placeholder::make('attachment_links')
                        ->label('Open')
                        ->visible(fn (?SupportTicket $record) => $record && count($record->attachments ?? []) > 0)
                        ->content(fn (?SupportTicket $record) => new \Illuminate\Support\HtmlString(collect($record?->attachments ?? [])
                            ->map(fn ($path, $i) => '<a href="' . e(route('ticket.attachment', [$record->id, $i])) . '" target="_blank" '
                                . 'style="display:inline-block;margin:.15rem .5rem .15rem 0;color:#ab222f;text-decoration:underline">'
                                . e(basename((string) $path)) . '</a>')
                            ->implode(''))),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        // User 2026-12-07: a click anywhere on the row opens the ticket popup.
        if ($table instanceof \App\Filament\Support\IclTable) {
            $table->rowClickOpens('chat');
        }

        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with('latestReply.user.roles')
                ->when(! static::forDealer(), fn ($q) => $q->with('branchTickets:id,branch_id,ticket_no,status,category')))
            ->columns([
                Tables\Columns\TextColumn::make('ticket_no')->label('Ticket #')->sortable()
                    // a past number (a ticket folded into this one by "Merge branch tickets") finds it too
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $search) => $query
                        ->where(fn ($w) => $w->where('support_tickets.ticket_no', 'like', "%{$search}%")
                            ->when(SupportTicket::hasMergedColumn(), fn ($x) => $x->orWhere('support_tickets.merged_ticket_nos', 'like', "%{$search}%"))))
                    ->description(fn (SupportTicket $r) => ($past = collect($r->merged_ticket_nos ?? []))->isEmpty() ? null
                        : __('was') . ' ' . $past->take(-3)->implode(', ') . ($past->count() > 3 ? ' +' . ($past->count() - 3) : '')),
                // User 2026-12-12: one line per branch — how many tickets it stands for, and their numbers.
                Tables\Columns\TextColumn::make('branch_tickets')->label('Branch tickets')
                    ->visible(fn () => ! static::forDealer())
                    ->state(function (SupportTicket $r) {
                        $all = $r->branch_id && ! $r->standsAlone() ? $r->branchTickets : collect([$r]);
                        $open = $all->where('status', 'open')->count();

                        return $all->count() . ($open ? ' (' . $open . ' ' . __('open') . ')' : '');
                    })
                    ->description(function (SupportTicket $r) {
                        $past = $r->branch_id && ! $r->standsAlone() ? $r->branchTickets->where('id', '!=', $r->id)->sortByDesc('id')->pluck('ticket_no') : collect();

                        return $past->isEmpty() ? null
                            : $past->take(3)->implode(', ') . ($past->count() > 3 ? ' +' . ($past->count() - 3) : '');
                    })
                    ->toggleable(),
                // User 2026-12-08: every column sorts.
                Tables\Columns\TextColumn::make('subject')->searchable()->sortable()->limit(45)->wrap(),
                Tables\Columns\TextColumn::make('member.member_code')->label('Distributor')->searchable()->sortable()->toggleable()
                    ->description(fn (SupportTicket $r) => $r->member?->name),
                Tables\Columns\TextColumn::make('branch.name')->label('Branch')->sortable()->toggleable()
                    ->visible(fn () => ! static::forDealer())
                    ->description(fn (SupportTicket $r) => trim(($r->branch?->city ?? '') . ' ' . ($r->branch?->phone ?? '')) ?: null),
                Tables\Columns\TextColumn::make('category')->badge()
                    ->formatStateUsing(fn (?string $state) => SupportTicket::CATEGORIES[$state] ?? $state)
                    ->color(fn (?string $state) => match ($state) {
                        SupportTicket::CATEGORY_CANCEL => 'danger', 'settlement' => 'warning', default => 'gray',
                    })
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('priority')->badge()
                    // by urgency (low → urgent), not by the alphabet
                    ->sortable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $direction) => $query
                        ->orderByRaw("CASE priority WHEN 'low' THEN 1 WHEN 'medium' THEN 2 WHEN 'high' THEN 3 WHEN 'urgent' THEN 4 ELSE 0 END "
                            . ($direction === 'desc' ? 'desc' : 'asc')))
                    ->color(fn (?string $state) => match ($state) {
                        'urgent' => 'danger',
                        'high' => 'warning',
                        'low' => 'gray',
                        default => 'info',
                    }),
                Tables\Columns\TextColumn::make('status')->badge()->sortable()
                    ->color(fn (?string $state) => $state === 'open' ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('assignee.name')->label('Assigned')->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('attachments')->label('Files')
                    ->state(fn (SupportTicket $r) => count($r->attachments ?? []))
                    ->sortable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $direction) => $query
                        ->orderByRaw('COALESCE(JSON_LENGTH(attachments), 0) ' . ($direction === 'desc' ? 'desc' : 'asc')))
                    ->icon('heroicon-m-paper-clip')->alignCenter(),
                Tables\Columns\TextColumn::make('replies_count')->counts('replies')->label('Replies')->sortable(),
                // User 2026-12-07: who spoke last — a dealer's word (or no reply yet) waits for Head Office.
                Tables\Columns\TextColumn::make('last_reply')->label('Last reply')->badge()
                    ->state(fn (SupportTicket $r) => match (true) {
                        $r->latestReply === null => 'No reply',
                        (bool) $r->latestReply->user?->isDistributor() => 'Dealer',
                        default => 'HQ',
                    })
                    ->color(fn (string $state) => $state === 'HQ' ? 'success' : 'warning')
                    // by the time of the newest reply; a ticket nobody answered sorts as the oldest
                    ->sortable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $direction) => $query
                        ->orderByRaw('(select max(r.created_at) from support_ticket_replies r where r.ticket_id = support_tickets.id) '
                            . ($direction === 'desc' ? 'desc' : 'asc')))
                    ->description(fn (SupportTicket $r) => $r->latestReply?->created_at?->format('d M Y H:i')),
                Tables\Columns\TextColumn::make('created_at')->dateTime('d M Y H:i')->sortable(),
            ])
            ->filters([
                // Board 2026-11-27: Head Office filters the tickets by what they ask for.
                Tables\Filters\SelectFilter::make('category')->options(SupportTicket::CATEGORIES)->multiple(),
                // User 2026-12-08: every filter takes several choices at once.
                Tables\Filters\SelectFilter::make('priority')->options(SupportTicket::PRIORITIES)->multiple(),
                Tables\Filters\SelectFilter::make('assigned_to')->label('Assigned to')->relationship('assignee', 'name',
                        fn ($query) => $query->whereHas('roles', fn ($q) => $q->whereIn('name', ['support', 'admin', 'super_admin'])))
                    ->multiple()->preload(),
            ])
            ->actions([
                // User 2026-12-07: the ticket opens in a POPUP like the Support Chat — the whole
                // conversation in full, rich-text reply, send & close — for Head Office and the dealer.
                Tables\Actions\Action::make('chat')
                    ->label('Open')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    // Head Office reads the whole branch in the popup, so the branch names it there
                    ->modalHeading(fn (SupportTicket $record) => ! static::forDealer() && $record->branch
                        ? $record->branch->pickLabel()
                        : $record->ticket_no . ' · ' . str($record->subject)->limit(70))
                    ->modalWidth('4xl')
                    ->modalContent(fn (SupportTicket $record) => view('filament.modals.support-ticket', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                // ONE button per row (user 2026-12-07): close / reopen and "Edit details" are in the popup.
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RepliesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSupportTickets::route('/'),
            'create' => Pages\CreateSupportTicket::route('/create'),
            'edit' => Pages\EditSupportTicket::route('/{record}/edit'),
        ];
    }
}
