<?php

namespace App\Filament\Resources;

use App\Filament\BaseResource;
use App\Filament\Concerns\HqOnly;
use App\Filament\Resources\ShowcaseProductResource\Pages;
use App\Models\ShowcaseProduct;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Showcase → Products (Head Office only): the brochures, brand materials, shop kits, calendars,
 * diaries, L-BOX, B-BOX … offered to dealers. Like an e-com product (name, MRP, offer, selling
 * price, category, image, description) but seen in the dealer login only.
 */
class ShowcaseProductResource extends BaseResource
{
    use HqOnly;

    protected static ?string $model = ShowcaseProduct::class;

    protected static ?string $navigationGroup = 'Showcase';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Showcase Products';

    protected static ?string $modelLabel = 'Showcase Product';

    protected static ?string $pluralModelLabel = 'Showcase Products';

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    /** Categories already in use, offered as suggestions (a new one can simply be typed). */
    public static function categories(): array
    {
        return ShowcaseProduct::query()->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->pluck('category')->all();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\TextInput::make('name')->label('Product')->required()->maxLength(160)->columnSpan(2),
                Forms\Components\TextInput::make('category')->label('Category')->maxLength(80)
                    ->datalist(fn () => static::categories() ?: ['Brochure', 'Brand material', 'Jewellery shop kit', 'Calendar', 'Diary', 'L-BOX', 'B-BOX', 'Accessories']),
                Forms\Components\TextInput::make('mrp')->label('MRP')->numeric()->minValue(0)->prefix('₹')->required()->default(0),
                Forms\Components\TextInput::make('selling_price')->label('Selling price')->numeric()->minValue(0)->prefix('₹')->required()->default(0)
                    ->lte('mrp')->validationMessages(['lte' => 'The selling price cannot be more than the MRP.']),
                Forms\Components\TextInput::make('offer')->label('Offer')->maxLength(120)->placeholder('e.g. New Year offer'),
                Forms\Components\Textarea::make('description')->label('Description')->rows(4)->maxLength(5000)->columnSpanFull(),
                Forms\Components\FileUpload::make('image_path')->label('Image')
                    ->image()->imageEditor()->disk('public')->directory('showcase')->maxSize(4096)
                    ->columnSpan(2),
                Forms\Components\Grid::make(1)->columnSpan(1)->schema([
                    Forms\Components\TextInput::make('sort')->label('Sort order')->numeric()->default(100),
                    Forms\Components\Toggle::make('is_active')->label('Shown to dealers')->default(true),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                Tables\Columns\ImageColumn::make('image_path')->label('Image')->disk('public')->square()->size(48),
                Tables\Columns\TextColumn::make('name')->label('Product')->searchable()->sortable()->wrap(),
                Tables\Columns\TextColumn::make('category')->label('Category')->badge()->color('gray')->searchable()->sortable()->placeholder('—'),
                Tables\Columns\TextColumn::make('mrp')->label('MRP')->money('INR')->alignRight()->sortable(),
                Tables\Columns\TextColumn::make('offer')->label('Offer')->state(fn (ShowcaseProduct $r) => $r->offerLabel())->placeholder('—'),
                Tables\Columns\TextColumn::make('selling_price')->label('Selling price')->money('INR')->alignRight()->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Shown')->boolean(),
                Tables\Columns\TextColumn::make('sort')->label('Sort')->numeric()->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')->label('Updated')->dateTime('d M Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')->options(fn () => array_combine(static::categories(), static::categories())),
                Tables\Filters\TernaryFilter::make('is_active')->label('Shown to dealers'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShowcaseProducts::route('/'),
            'create' => Pages\CreateShowcaseProduct::route('/create'),
            'edit' => Pages\EditShowcaseProduct::route('/{record}/edit'),
        ];
    }
}
