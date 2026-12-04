<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;

use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\TestimonialResource\Pages;
use App\Models\Testimonial;
use App\Support\Translatable;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class TestimonialResource extends BaseResource
{
    use HqOnly;
    protected static ?string $model = Testimonial::class;

    protected static ?string $navigationGroup = 'Website';

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\TextInput::make('name')->required()->maxLength(150),
                Forms\Components\TextInput::make('location')->maxLength(150),
                Forms\Components\Select::make('rating')->options(array_combine(range(1, 5), range(1, 5)))->default(5)->required(),
                Forms\Components\TextInput::make('sort')->numeric()->default(0),
                Forms\Components\FileUpload::make('image_path')->image()->directory('testimonials'),
                Forms\Components\Toggle::make('is_published')->default(true),
            ]),
            Translatable::fieldset('body', 'Testimonial', textarea: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('location'),
            Tables\Columns\TextColumn::make('rating')->badge(),
            Tables\Columns\TextColumn::make('source')->label('Source')->badge()
                // Filament passes closure arguments by NAME: it must be $state
                ->formatStateUsing(fn (?string $state) => $state === 'google_play' ? 'Google Play' : 'Manual')
                ->color(fn (?string $state) => $state === 'google_play' ? 'success' : 'gray'),
            Tables\Columns\IconColumn::make('is_published')->boolean(),
            Tables\Columns\TextColumn::make('sort')->sortable(),
        ])->actions([
            // board 2026-12-04: answer a Play Store review from here (Google lists only the last
            // 7 days as cards above; an older one is answered from its row)
            Tables\Actions\Action::make('reply')->label('Reply')->icon('heroicon-o-chat-bubble-left-ellipsis')->color('success')
                ->visible(fn (Testimonial $record) => $record->source === 'google_play' && filled($record->source_ref)
                    && ! str_starts_with((string) $record->source_ref, 'csv-') && app(\App\Services\Google\PlayReviews::class)->configured())
                ->modalHeading(fn (Testimonial $record) => 'Reply to ' . $record->name)->modalWidth('md')->modalSubmitActionLabel('Send reply')
                ->form(fn (Testimonial $record) => [
                    Forms\Components\Placeholder::make('review')->label($record->rating . ' ★')
                        ->content(Translatable::pick($record->body)),
                    Forms\Components\Textarea::make('text')->label('Reply')->rows(4)->required()
                        ->maxLength(\App\Services\Google\PlayReviews::REPLY_MAX),
                ])
                ->action(function (Testimonial $record, array $data) {
                    try {
                        app(\App\Services\Google\PlayReviews::class)->reply((string) $record->source_ref, (string) $data['text']);
                    } catch (\Throwable $e) {
                        \Filament\Notifications\Notification::make()->danger()->title('Google refused the reply')
                            ->body(mb_substr(\App\Services\Google\PlayReviews::said($e), 0, 400))->persistent()->send();

                        return;
                    }
                    \Filament\Notifications\Notification::make()->success()->title('Reply published on the Play Store')->send();
                }),
            Tables\Actions\EditAction::make(),
        ])
          ->filters([
              Tables\Filters\SelectFilter::make('source')->label('Source')
                  ->options(['google_play' => 'Google Play'])->placeholder('All'),
              Tables\Filters\TernaryFilter::make('is_published')->label('Published'),
          ])
          ->defaultSort('created_at', 'desc')
          // board 2026-12-03: an import arrives unpublished — publish the chosen ones in one go
          ->bulkActions([Tables\Actions\BulkActionGroup::make([
              Tables\Actions\BulkAction::make('publish')->label('Publish')->icon('heroicon-o-eye')->color('success')
                  ->action(fn (\Illuminate\Support\Collection $records) => $records->each->update(['is_published' => true]))
                  ->deselectRecordsAfterCompletion(),
              Tables\Actions\BulkAction::make('unpublish')->label('Unpublish')->icon('heroicon-o-eye-slash')->color('gray')
                  ->action(fn (\Illuminate\Support\Collection $records) => $records->each->update(['is_published' => false]))
                  ->deselectRecordsAfterCompletion(),
              Tables\Actions\DeleteBulkAction::make(),
          ])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTestimonials::route('/'),
            'create' => Pages\CreateTestimonial::route('/create'),
            'edit' => Pages\EditTestimonial::route('/{record}/edit'),
        ];
    }
}
