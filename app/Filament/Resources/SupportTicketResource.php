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
     * Is the list narrowed by a search or a filter? The Support Chat list (one line per phone
     * number) lists every row again while it is, so nothing that matches is hidden behind another
     * row. $ignore = filters that do not count.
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

    public static function form(Form $form): Form
    {
        $desk = \App\Services\Support\TicketDesk::class;
        $request = fn (Forms\Get $get, string $operation) => $operation === 'create' && $desk::isChangeRequest($get('category'));
        $member = fn (Forms\Get $get) => Member::find($get('member_id'));
        // what was typed is read again whenever the wording or the distributor changes
        $read = function (Forms\Get $get, Forms\Set $set, string $operation) use ($desk) {
            if ($operation !== 'create') {
                return;
            }
            $found = $desk::read($get('subject'), $get('member_id') ? (int) $get('member_id') : null);
            if ($found['category'] && blank($get('category'))) {
                $set('category', $found['category']);
            }
            if ($found['member_id'] && blank($get('member_id'))) {
                $set('member_id', $found['member_id']);
            }
            foreach (['new_phone', 'new_name'] as $field) {
                if ($found[$field] && blank($get('req_' . $field))) {
                    $set('req_' . $field, $found[$field]);
                }
            }
        };
        $document = fn (string $key) => Forms\Components\FileUpload::make('doc_' . $key)
            ->label(fn (Forms\Get $get) => $desk::DOCUMENTS[$get('category')][$key] ?? ucfirst($key))
            ->visible(fn (Forms\Get $get) => isset($desk::DOCUMENTS[$get('category')][$key]))
            ->multiple()->maxFiles(3)->disk('local')->directory('ticket-attachments')->visibility('private')->maxSize(10240)
            ->acceptedFileTypes(['image/*', 'application/pdf'])
            ->required()->validationMessages(['required' => 'Attach this document to submit the request.'])
            ->downloadable(false)->openable(false);

        return $form->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\TextInput::make('subject')->maxLength(200)->columnSpanFull()
                    // a change request writes its own subject from the form
                    ->required(fn (Forms\Get $get, string $operation) => ! $request($get, $operation))
                    ->live(onBlur: true)->afterStateUpdated($read),
                Forms\Components\Select::make('category')->options(SupportTicket::CATEGORIES)->native(false)->required()->searchable()->live()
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
                    ->searchable()->preload(false)->live()->afterStateUpdated($read)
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
                // User 2026-12-23: the Track screens that answer this kind of ticket — look there first.
                Forms\Components\Placeholder::make('guides')->label('Check first')->columnSpanFull()
                    ->visible(fn (Forms\Get $get) => filled($get('category')) && $desk::guides($get('category')) !== [])
                    ->content(fn (Forms\Get $get) => new \Illuminate\Support\HtmlString(collect($desk::guides($get('category'), $member($get), $get('subject')))
                        ->map(fn ($g) => '<a href="' . e($g['url']) . '" target="_blank" rel="noopener" '
                            . 'style="display:inline-block;margin:.1rem .5rem .1rem 0;padding:.2rem .7rem;border-radius:999px;border:1px solid #ab222f;color:#ab222f;font-weight:600;font-size:.8rem">'
                            . e(__($g['label'])) . '</a>')->implode(''))),
            ]),

            // User 2026-12-23: a change request is a form — the new value, the reason, the documents.
            Forms\Components\Section::make('Request details')
                ->visible($request)->columns(2)
                ->schema([
                    Forms\Components\Placeholder::make('req_current')->label('Now on record')->columnSpanFull()
                        ->content(fn (Forms\Get $get) => ($m = $member($get)) ? $m->member_code . ' · ' . $m->name . ' · ' . $m->phone : __('Choose the distributor above.')),
                    Forms\Components\TextInput::make('req_new_name')
                        ->label(fn (Forms\Get $get) => $get('category') === $desk::TRANSFER ? 'Name of the new person' : 'Correct name')
                        ->visible(fn (Forms\Get $get) => in_array($get('category'), [$desk::NAME, $desk::TRANSFER], true))
                        ->required()->maxLength(150)
                        ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get, $member) {
                            if (($m = $member($get)) && mb_strtoupper(trim((string) $value)) === mb_strtoupper(trim((string) $m->name))) {
                                $fail('This is the name already on record.');
                            }
                        }),
                    Forms\Components\TextInput::make('req_new_phone')
                        ->label(fn (Forms\Get $get) => $get('category') === $desk::TRANSFER ? 'Mobile number of the new person' : 'New mobile number')
                        ->visible(fn (Forms\Get $get) => in_array($get('category'), [$desk::PHONE, $desk::TRANSFER], true))
                        ->required(fn (Forms\Get $get) => $get('category') === $desk::PHONE)
                        ->tel()->regex('/^[6-9]\d{9}$/')->validationMessages(['regex' => 'Enter the 10-digit mobile number.'])
                        ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get, $member, $desk) {
                            if ($get('category') === $desk::PHONE && ($m = $member($get)) && $desk::digits((string) $value) === $desk::digits($m->phone)) {
                                $fail('This is the number already on record.');
                            }
                        })
                        ->helperText(fn (Forms\Get $get) => filled($get('req_new_phone'))
                            && ($n = Member::where('phone', $get('req_new_phone'))->where('id', '!=', (int) $get('member_id'))->count()) > 0
                                ? __(':n other distributor ID(s) already use this number.', ['n' => $n]) : null)
                        ->live(onBlur: true),
                    Forms\Components\TextInput::make('req_relation')->label('Relation to the present holder')
                        ->visible(fn (Forms\Get $get) => $get('category') === $desk::TRANSFER)->required()->maxLength(60),
                    Forms\Components\Select::make('req_kyc_field')->label('Detail to change')->options($desk::KYC_FIELDS)->native(false)
                        ->visible(fn (Forms\Get $get) => $get('category') === $desk::KYC)->required(),
                    Forms\Components\TextInput::make('req_new_value')->label('Correct detail')
                        ->visible(fn (Forms\Get $get) => $get('category') === $desk::KYC)->required()->maxLength(250),
                    Forms\Components\Textarea::make('req_reason')->label('Reason')->rows(2)->required()->maxLength(500)->columnSpanFull(),
                    $document('letter'), $document('aadhaar'), $document('pan'), $document('proof'),
                ]),

            // The request as it was raised — read-only once the ticket exists.
            Forms\Components\Section::make('Request')
                ->visible(fn (?SupportTicket $record) => $record !== null && $desk::rows($record) !== [])
                ->schema([
                    Forms\Components\Placeholder::make('request_rows')->hiddenLabel()
                        ->content(fn (?SupportTicket $record) => new \Illuminate\Support\HtmlString(collect($record ? $desk::rows($record) : [])
                            ->map(fn ($v, $label) => '<div><span style="color:#6b7280">' . e(__($label)) . ':</span> '
                                . ($v[0] !== null ? e($v[0]) . ' → ' : '') . '<strong>' . e($v[1]) . '</strong></div>')->implode(''))),
                ]),

            // Board phase 2 (2026-08-28): a ticket cannot be raised without at least one
            // photo / file. Private disk; served through /admin/ticket-attachments (auth).
            Forms\Components\Section::make('Attachments')
                ->description('Attach a photo or file that shows the issue — required to submit the ticket.')
                ->hidden($request)   // a request carries its named documents above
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
            ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with('latestReply.user.roles'))
            ->columns([
                Tables\Columns\TextColumn::make('ticket_no')->label('Ticket #')->sortable()
                    // a past number (a ticket folded into this one between 2026-12-12 and 2026-12-16) finds it too
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query, string $search) => $query
                        ->where(fn ($w) => $w->where('support_tickets.ticket_no', 'like', "%{$search}%")
                            ->when(SupportTicket::hasMergedColumn(), fn ($x) => $x->orWhere('support_tickets.merged_ticket_nos', 'like', "%{$search}%"))))
                    ->description(fn (SupportTicket $r) => ($past = collect($r->merged_ticket_nos ?? []))->isEmpty() ? null
                        : __('was') . ' ' . $past->take(-3)->implode(', ') . ($past->count() > 3 ? ' +' . ($past->count() - 3) : '')),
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
                    ->modalHeading(fn (SupportTicket $record) => $record->ticket_no . ' · ' . str($record->subject)->limit(70))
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
