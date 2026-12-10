<?php

namespace ScrambleEggConverter\Filament\Admin\Pages;

use App\Enums\TablerIcon;
use App\Models\Egg;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ScrambleEggConverter extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Eggs;

    protected static ?int $navigationSort = 11;

    protected string $view = 'scramble-egg-converter::filament.admin.pages.scramble-egg-converter';

    public static function getNavigationLabel(): string
    {
        return 'Scramble Egg Converter';
    }

    public function getTitle(): string
    {
        return 'Scramble Egg Converter';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Developer';
    }

    public static function canAccess(): bool
    {
    /** @var \App\Models\User $user */
    $user = auth()->user();

    if (!$user) return false;
    if ($user->isRootAdmin()) return true;

    return $user->getAllPermissions()->pluck('name')->contains('egg export');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Egg::query()
                    ->withCount('servers')
            )
            ->defaultSort('name', 'asc')
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('name', $direction))
                    ->description(fn (Egg $record): ?string => $record->description ? str($record->description)->limit(80)->toString() : null)
                    ->wrap(),
                TextColumn::make('author')
                    ->searchable()
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('author', $direction))
                    ->toggleable(),
                TextColumn::make('servers_count')
                    ->label('Servers')
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('servers_count', $direction)),
            ])
            ->recordActions([
                Action::make('exclude_export_pelican')
                    ->label('Pelican (PLCN_v3)')
                    ->color('gray')
                    ->icon(TablerIcon::Download)
                    ->button()
                    ->schema([
                        Select::make('format')
                            ->label('PLCN_v3 Format')
                            ->options([
                                'yaml' => 'YAML',
                                'json' => 'JSON',
                            ])
                            ->default('yaml')
                            ->required(),
                    ])
                    ->action(fn (Egg $record, array $data) => $this->download($record->id, 'pelican', $data['format'] ?? 'yaml')),
                Action::make('exclude_export_pterodactyl')
                    ->label('Pterodactyl')
                    ->color('primary')
                    ->icon(TablerIcon::Download)
                    ->button()
                    ->action(fn (Egg $record) => $this->download($record->id, 'pterodactyl')),
            ])
            ->toolbarActions([
                BulkAction::make('bulk_export_pelican')
                    ->label('Export Pelican PLCN_v3')
                    ->icon(TablerIcon::Download)
                    ->schema([
                        Select::make('format')
                            ->label('PLCN_v3 Format')
                            ->options([
                                'yaml' => 'YAML',
                                'json' => 'JSON',
                            ])
                            ->default('yaml')
                            ->required(),
                    ])
                    ->action(fn (Collection $records, array $data) => $this->downloadBulk($records, 'pelican', $data['format'] ?? 'yaml')),
                BulkAction::make('bulk_export_pterodactyl')
                    ->label('Export Pterodactyl PTDL_v2')
                    ->icon(TablerIcon::Download)
                    ->action(fn (Collection $records) => $this->downloadBulk($records, 'pterodactyl')),
            ])
            ->emptyStateHeading('No eggs found.');
    }

    public function download(int $eggId, string $target, ?string $pelicanFormat = null): ?StreamedResponse
    {
        if (!in_array($target, ['pelican', 'pterodactyl'], true)) {
            Notification::make()
                ->danger()
                ->title('Invalid export type.')
                ->send();

            return null;
        }

        $egg = Egg::query()->find($eggId);
        if (!$egg) {
            Notification::make()
                ->danger()
                ->title('Egg not found.')
                ->send();

            return null;
        }

        if ($target === 'pelican' && !in_array($pelicanFormat, ['json', 'yaml'], true)) {
            $pelicanFormat = 'yaml';
        }

        $payload = app(\ScrambleEggConverter\Services\EggExportConverterService::class)->export($egg, $target, $pelicanFormat); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions
        $isPelican = $target === 'pelican';
        $extension = $isPelican ? ($pelicanFormat === 'json' ? 'json' : 'yaml') : 'json';
        $fileName = sprintf('%s-%s.%s', $target, $egg->getKebabName(), $extension);

        return response()->streamDownload(function () use ($payload) {
            echo $payload;
        }, $fileName, [
            'Content-Type' => $isPelican
                ? (($pelicanFormat === 'json') ? 'application/json' : 'application/x-yaml')
                : 'application/json',
        ]);
    }

    /**
     * @param Collection<int, Egg> $eggs
     */
    public function downloadBulk(Collection $eggs, string $target, ?string $pelicanFormat = null): ?StreamedResponse
    {
        if ($eggs->isEmpty()) {
            Notification::make()
                ->danger()
                ->title('Select at least one egg to export.')
                ->send();

            return null;
        }

        if (!in_array($target, ['pelican', 'pterodactyl'], true)) {
            Notification::make()
                ->danger()
                ->title('Invalid export type.')
                ->send();

            return null;
        }

        if ($target === 'pelican' && !in_array($pelicanFormat, ['json', 'yaml'], true)) {
            $pelicanFormat = 'yaml';
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'egg-export-');
        if ($tempPath === false) {
            throw new \RuntimeException('Unable to create temporary archive for egg export.');
        }

        $archive = new ZipArchive();
        if ($archive->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tempPath);
            throw new \RuntimeException('Unable to create archive for egg export.');
        }

        try {
            $converter = app(\ScrambleEggConverter\Services\EggExportConverterService::class); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions
            $extension = $target === 'pelican' && $pelicanFormat === 'yaml' ? 'yaml' : 'json';
            foreach ($eggs as $egg) {
                $payload = $converter->export($egg, $target, $pelicanFormat);
                $archive->addFromString(
                    sprintf('%s-%s.%s', $target, $egg->getKebabName(), $extension),
                    $payload
                );
            }
        } catch (\Throwable $exception) {
            $archive->close();
            @unlink($tempPath);
            throw $exception;
        }

        $archive->close();
        $formatSuffix = $target === 'pelican' ? '-' . $pelicanFormat : '';
        $fileName = sprintf('%s-eggs%s.zip', $target, $formatSuffix);

        return response()->streamDownload(function () use ($tempPath) {
            readfile($tempPath);
            @unlink($tempPath);
        }, $fileName, [
            'Content-Type' => 'application/zip',
        ]);
    }
}
