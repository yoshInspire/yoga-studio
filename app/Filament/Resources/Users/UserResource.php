<?php

namespace App\Filament\Resources\Users;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Services\FamilyService;
use App\Support\PhoneNormalizer;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationLabel = 'Пользователи';

    protected static ?string $modelLabel = 'пользователь';

    protected static ?string $pluralModelLabel = 'пользователи';

    protected static ?string $recordTitleAttribute = 'last_name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Личные данные')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('last_name')
                                ->label('Фамилия')
                                ->required()
                                ->maxLength(100),
                            TextInput::make('first_name')
                                ->label('Имя')
                                ->required()
                                ->maxLength(100),
                        ]),
                        TextInput::make('patronymic')
                            ->label('Отчество')
                            ->maxLength(100),
                        Grid::make(3)->schema([
                            TextInput::make('birth_day')
                                ->label('День')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(31),
                            TextInput::make('birth_month')
                                ->label('Месяц')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(12),
                            TextInput::make('birth_year')
                                ->label('Год')
                                ->numeric()
                                ->minValue(1920)
                                ->maxValue(2026),
                        ]),
                    ]),
                Section::make('Ограничения по здоровью')
                    ->description('Видит администратор. Тренер видит примечание только при включённой галке ниже.')
                    ->visible(fn (Get $get): bool => $get('role') === UserRole::Client->value)
                    ->schema([
                        Textarea::make('health_note')
                            ->label('Примечание')
                            ->rows(4)
                            ->maxLength(5000)
                            ->columnSpanFull(),
                        Toggle::make('health_note_visible_to_trainer')
                            ->label('Доступна информация для тренера')
                            ->default(false),
                        DateTimePicker::make('offer_accepted_at')
                            ->label('Оферта принята')
                            ->seconds(false)
                            ->native(false)
                            ->displayFormat('d.m.Y H:i')
                            ->helperText('Дата и время согласия с офертой. Для клиентов, заведённых вручную, можно указать здесь.'),
                    ]),
                Section::make('Контакты и доступ')
                    ->description(fn (Get $get): ?string => in_array($get('role'), [UserRole::Client->value, UserRole::Trainer->value], true)
                        ? 'После сохранения нажмите «Отправить доступ» — система сгенерирует пароль и отправит его на email (и в Telegram, если привязан).'
                        : null)
                    ->schema([
                        TextInput::make('phone')
                            ->label('Телефон')
                            // У ребёнка без входа телефона нет: звонят представителю.
                            ->required(fn (?User $record): bool => ! ($record?->isManagedProfile() ?? false))
                            ->helperText(fn (?User $record): ?string => $record?->isManagedProfile()
                                ? 'Профиль ребёнка: телефон представителя — '.($record->guardian?->formattedPhone() ?? '—').'. Чтобы дать ребёнку свой вход — «Семья» → «Отделить профиль».'
                                : null)
                            ->placeholder('+7 (___) ___-__-__')
                            ->maxLength(18)
                            ->extraInputAttributes([
                                'data-phone-mask' => true,
                                'inputmode' => 'tel',
                                'autocomplete' => 'tel',
                            ])
                            ->mutateStateForValidationUsing(fn (?string $state) => PhoneNormalizer::normalize($state) ?? $state)
                            ->dehydrateStateUsing(fn (?string $state) => PhoneNormalizer::normalize($state))
                            ->formatStateUsing(fn (?string $state) => PhoneNormalizer::format($state) ?? $state)
                            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (! is_string($value) || strlen($value) !== 11 || PhoneNormalizer::normalize($value) === null) {
                                    $fail('Введите корректный номер телефона.');
                                }
                            })
                            ->unique(ignoreRecord: true),
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Нужен для отправки временного пароля и уведомлений. Telegram администратор не привязывает — клиент может сделать это сам в личном кабинете после входа.'),
                        Toggle::make('mailings_subscribed')
                            ->label('Получает рассылки')
                            ->default(true)
                            // В базе дата отказа, а `mailings_subscribed` — аксессор, которого нет
                            // в `attributesToArray()`: без этого карточка открывалась с выключенным
                            // переключателем, и сохранение карточки отписывало клиента (29.11.2026).
                            ->afterStateHydrated(function (Toggle $component, ?User $record): void {
                                if ($record !== null) {
                                    $component->state($record->isSubscribedToMailings());
                                }
                            })
                            ->visible(fn (Get $get): bool => $get('role') === UserRole::Client->value)
                            ->helperText('Анонс расписания на неделю, новости, объявления, поздравления. Письма о записях клиента, отмене занятия и абонементе приходят всегда — от них отписаться нельзя. Клиент управляет этим и сам: ссылкой в подвале письма или в личном кабинете. Если клиент отписался сам, включайте снова только с его согласия.'),
                        Select::make('role')
                            ->label('Роль')
                            ->options(collect(UserRole::cases())->mapWithKeys(
                                fn (UserRole $role) => [$role->value => $role->label()]
                            )->all())
                            ->required()
                            ->default(UserRole::Client->value)
                            ->live(),
                        TextInput::make('password')
                            ->label('Пароль')
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => $get('role') === UserRole::Admin->value)
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create' && $get('role') === UserRole::Admin->value)
                            ->dehydrated(fn (?string $state, Get $get): bool => $get('role') === UserRole::Admin->value && filled($state))
                            ->minLength(8)
                            ->helperText('Только для администраторов. Клиентам и тренерам пароль высылается кнопкой «Отправить доступ».'),
                    ]),
                Section::make('Семья')
                    ->description('Владелец абонемента может открыть его участникам семьи — занятие спишется с его абонемента. Управление — кнопкой «Семья» вверху страницы.')
                    ->visible(fn (?User $record): bool => $record !== null && $record->isClient())
                    ->schema([
                        Placeholder::make('family_overview')
                            ->hiddenLabel()
                            ->content(fn (?User $record) => $record !== null ? self::familySummary($record) : ''),
                    ]),
                Section::make('Профиль на сайте')
                    ->description('Для пользователей с ролью «Тренер»: фото и описание на главной странице.')
                    ->visible(fn (Get $get): bool => $get('role') === UserRole::Trainer->value)
                    ->schema([
                        Toggle::make('show_on_site')
                            ->label('Показывать в блоке «Тренеры» на главной')
                            ->default(true),
                        TextInput::make('site_sort_order')
                            ->label('Порядок на сайте')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->helperText('Меньшее число — выше в списке.'),
                        FileUpload::make('trainer_photo_path')
                            ->label('Фото')
                            ->image()
                            ->disk('public')
                            ->directory('trainers')
                            ->imageEditor()
                            ->maxSize(8192),
                        TextInput::make('trainer_title')
                            ->label('Подпись под именем')
                            ->maxLength(255)
                            ->placeholder('Например: Тренер · аэройога и силовые практики'),
                        Textarea::make('trainer_bio')
                            ->label('Описание')
                            ->rows(4)
                            ->maxLength(2000),
                    ]),
            ]);
    }

    /**
     * Семья клиента одним блоком: состав и кому открыты абонементы.
     */
    public static function familySummary(User $record): HtmlString
    {
        $family = app(FamilyService::class)->overview($record);
        $group = $family['group'];

        if ($group === null) {
            $lines = ['Не состоит в семье.'];
        } else {
            $lines = [];

            if ($record->isManagedProfile()) {
                $lines[] = '<strong>Профиль ребёнка без своего входа.</strong> Представитель: '.e($record->guardian?->fullName() ?? '—')
                    .'. Уведомления уходят ему.';
            }

            $names = collect($group['members'])
                ->map(fn (array $m) => e($m['name']).match (true) {
                    $m['is_owner'] => ' (глава)',
                    $m['is_child'] ?? false => ' (ребёнок, представитель — '.e((string) $m['guardian_name']).')',
                    default => '',
                })
                ->implode(', ');
            $byId = collect($group['members'])->pluck('name', 'id');

            $lines[] = '<strong>Состав:</strong> '.$names;

            foreach ($family['my_subscriptions'] as $sub) {
                $to = collect($sub['shared_with'])->map(fn (int $id) => e($byId[$id] ?? ''))->filter()->implode(', ');
                $lines[] = e($sub['type_short']).' до '.e($sub['ends_at']).' (осталось '.$sub['sessions_remaining'].'): '
                    .($to !== '' ? 'открыт — '.$to : 'никому не открыт');
            }
        }

        foreach ($family['shared_with_me'] as $sub) {
            $lines[] = 'Открыт ему: '.e($sub['type_short']).' владельца '.e($sub['owner_name'])
                .', осталось '.$sub['sessions_remaining'].', до '.e($sub['ends_at']);
        }

        return new HtmlString(implode('<br>', $lines));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('last_name')
                    ->label('Фамилия')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('first_name')
                    ->label('Имя')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label('Телефон')
                    ->formatStateUsing(fn (?string $state) => PhoneNormalizer::format($state) ?? '—')
                    ->placeholder(fn (User $record) => $record->isManagedProfile()
                        ? 'ребёнок · '.($record->guardian?->shortName() ?? '')
                        : '—')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('role')
                    ->label('Роль')
                    ->badge()
                    ->formatStateUsing(fn (UserRole $state) => $state->label()),
                TextColumn::make('mailings_opt_out_at')
                    ->label('Рассылки')
                    ->badge()
                    ->formatStateUsing(fn ($state) => filled($state) ? 'Отписан' : 'Подписан')
                    ->color(fn ($state) => filled($state) ? 'warning' : 'gray')
                    ->tooltip(fn ($state) => filled($state)
                        ? 'Отписался '.$state->format('d.m.Y')
                        : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('health_note')
                    ->label('Здоровье')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => filled($state) ? 'Есть примечание' : '')
                    ->color(fn (?string $state) => filled($state) ? 'warning' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('health_note_visible_to_trainer')
                    ->label('Тренеру')
                    ->formatStateUsing(fn (?bool $state) => $state ? 'Да' : '')
                    ->badge()
                    ->color(fn (?bool $state) => $state ? 'success' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('offer_accepted_at')
                    ->label('Оферта')
                    ->formatStateUsing(fn (?string $state) => filled($state) ? 'Да' : 'Нет')
                    ->badge()
                    ->color(fn (?string $state) => filled($state) ? 'success' : 'warning')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Регистрация')
                    ->dateTime('d.m.Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('last_name')
            ->filters([
                SelectFilter::make('role')
                    ->label('Роль')
                    ->options(collect(UserRole::cases())->mapWithKeys(
                        fn (UserRole $role) => [$role->value => $role->label()]
                    )->all()),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->stackedOnMobile();
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['last_name', 'first_name', 'phone', 'email'];
    }
}
