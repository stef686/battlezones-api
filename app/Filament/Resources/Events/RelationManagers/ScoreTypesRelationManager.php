<?php

namespace App\Filament\Resources\Events\RelationManagers;

use App\Enums\SortDirection;
use App\Models\Event;
use App\Models\EventScoreType;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ScoreTypesRelationManager extends RelationManager
{
    protected static string $relationship = 'scoreTypes';

    /**
     * Whether the Event has Results, and so whether its entered columns are
     * fixed. Asked once per request rather than once per row and action.
     */
    private ?bool $hasResults = null;

    private function hasResults(): bool
    {
        $event = $this->getOwnerRecord();

        return $this->hasResults ??= $event instanceof Event && $event->hasResults();
    }

    public function table(Table $table): Table
    {
        $schema = [
            TextInput::make('name')
                ->required()
                ->maxLength(255),
            TextInput::make('abbreviation')
                ->required()
                ->maxLength(8)
                ->helperText('The heading shown over the column on a game and in the standings, e.g. MP.'),
            TextInput::make('slug')
                ->required()
                ->maxLength(255),
            Select::make('sort_direction')
                ->required()
                ->enum(SortDirection::class)
                ->options(SortDirection::class),
            // Once Results are in, no column switches between entered and
            // worked out: every Result carries a value for each entered one.
            Toggle::make('is_derived')
                ->default(false)
                ->disabled(fn (): bool => $this->hasResults()),
            Toggle::make('is_primary')
                ->label('Primary')
                ->helperText('The one score shown on game listings. Only the first is used.')
                ->default(false),
            TextInput::make('ranking_order')
                ->numeric()
                ->nullable(),
            TextInput::make('win_points')
                ->numeric()
                ->nullable(),
            TextInput::make('draw_points')
                ->numeric()
                ->nullable(),
            TextInput::make('loss_points')
                ->numeric()
                ->nullable(),
            TextInput::make('display_order')
                ->required()
                ->numeric()
                ->default(0),
        ];

        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->sortable(),
                TextColumn::make('abbreviation'),
                TextColumn::make('slug')
                    ->sortable(),
                TextColumn::make('sort_direction')
                    ->sortable(),
                IconColumn::make('is_derived')
                    ->boolean()
                    ->sortable(),
                IconColumn::make('is_primary')
                    ->label('Primary')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('ranking_order')
                    ->sortable(),
                TextColumn::make('display_order')
                    ->sortable(),
            ])
            ->defaultSort('display_order')
            ->headerActions([
                // Hidden once Results are in: an entered column added then
                // would leave every earlier Result without a value, and a
                // worked-out one is added from the Event format screen, which
                // works it out for the Games already played.
                CreateAction::make()
                    ->schema($schema)
                    ->hidden(fn (): bool => $this->hasResults()),
            ])
            ->recordActions([
                EditAction::make()
                    ->schema($schema),
                DeleteAction::make()
                    ->hidden(fn (EventScoreType $record): bool => ! $record->is_derived && $this->hasResults()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->hidden(fn (): bool => $this->hasResults()),
                ]),
            ]);
    }
}
