<?php

namespace App\Filament\Resources\SupportTicketResource\RelationManagers;

use App\Livewire\SupportChatPanel;
use App\Livewire\SupportTicketPanel;
use App\Models\SupportTicketReply;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/** The ticket's reply trail — oldest first, like a conversation transcript. */
class RepliesRelationManager extends RelationManager
{
    protected static string $relationship = 'replies';

    protected static ?string $title = 'Replies';

    public function form(Form $form): Form
    {
        return $form->schema([
            // User 2026-12-07: rich text here too — saved as body_html, with the plain text in body.
            Forms\Components\RichEditor::make('body_html')->label('Reply')->required()
                ->toolbarButtons(['bold', 'italic', 'underline', 'strike', 'bulletList', 'orderedList', 'link', 'blockquote', 'undo', 'redo'])
                ->maxLength(8000)->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('When')->dateTime('d M Y H:i'),
                Tables\Columns\TextColumn::make('user.name')->label('By')->placeholder('—'),
                // the whole reply, with its formatting — never cut
                Tables\Columns\TextColumn::make('body')->label('Reply')->wrap()
                    ->formatStateUsing(fn (SupportTicketReply $record) => new HtmlString(
                        '<div class="icl-chat-bubble">' . SupportTicketPanel::bodyHtml($record) . '</div>')),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Add reply')
                    ->mutateFormDataUsing(function (array $data): array {
                        $html = (string) ($data['body_html'] ?? '');
                        $data['user_id'] = auth()->id();
                        $data['body'] = SupportChatPanel::plain($html);
                        $data['body_html'] = SupportChatPanel::clean($html);

                        return $data;
                    }),
            ])
            ->actions([
                Tables\Actions\DeleteAction::make()->visible(fn () => auth()->user()?->isSuperAdmin() ?? false),
            ]);
    }
}
