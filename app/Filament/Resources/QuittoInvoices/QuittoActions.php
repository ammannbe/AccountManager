<?php

namespace App\Filament\Resources\QuittoInvoices;

use App\Auth\Permissions;
use App\Enums\QuittoInvoiceState;
use App\Filament\Resources\Users\UserResource;
use App\Models\QuittoInvoice;
use App\Models\User;
use App\Quitto\Quitto;
use App\Quitto\QuittoCustomers;
use App\Quitto\QuittoException;
use App\Quitto\QuittoPdf;
use App\Quitto\QuittoSync;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin actions of the Quitto integration (docs/QUITTO.md): link a user to a Quitto customer,
 * unlink, load the invoices, PDF and the way to the (manual) suspend actions.
 */
class QuittoActions
{
    /**
     * Header actions of the user page.
     *
     * @return list<Action>
     */
    public static function user(): array
    {
        return [self::link(), self::sync(), self::unlink()];
    }

    public static function link(): Action
    {
        return Action::make('quittoLink')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
            ->label(__('Link to Quitto'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (User $record): bool => app(Quitto::class)->enabled() && $record->quitto_customer_id === null)
            ->modalHeading(__('Link to Quitto'))
            ->modalDescription(fn (User $record): string => $record->hasEmail()
                ? __('Customers with the external reference :ref, otherwise with the email address :email. A new customer gets the name, email, billing address and the external reference.', [
                    'ref' => app(Quitto::class)->externalRef($record),
                    'email' => $record->email,
                ])
                : __('Customers with the external reference :ref (the person has no email address). A new customer gets the name, billing address and the external reference.', [
                    'ref' => app(Quitto::class)->externalRef($record),
                ]))
            ->modalSubmitActionLabel(__('Link'))
            ->schema(fn (User $record): array => self::linkSchema($record))
            ->action(function (User $record, array $data): void {
                $customers = app(QuittoCustomers::class);

                try {
                    $warnings = match ($data['choice']) {
                        'new' => $customers->create($record),
                        'id' => $customers->link($record, (int) $data['customer_id']),
                        default => $customers->link($record, (int) $data['choice']),
                    };
                } catch (QuittoException $exception) {
                    Notification::make()->title(__('Linking failed'))->body(self::message($exception))->danger()->send();

                    return;
                }

                Notification::make()
                    ->title(__('Linked to the Quitto customer :id.', ['id' => $record->quitto_customer_id]))
                    ->body($warnings === [] ? null : implode("\n", $warnings))
                    ->{$warnings === [] ? 'success' : 'warning'}()
                    ->send();
            });
    }

    public static function unlink(): Action
    {
        return Action::make('quittoUnlink')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
            ->label(__('Unlink from Quitto'))
            ->icon('heroicon-o-link-slash')
            ->color('gray')
            ->visible(fn (User $record): bool => app(Quitto::class)->enabled() && $record->quitto_customer_id !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (User $record): string => __('The user no longer sees the invoices of the Quitto customer :id; the local copies are removed. Nothing changes in Quitto.', ['id' => $record->quitto_customer_id]))
            ->action(function (User $record): void {
                app(QuittoCustomers::class)->unlink($record);
                Notification::make()->title(__('Unlinked from Quitto.'))->success()->send();
            });
    }

    public static function sync(): Action
    {
        return Action::make('quittoSync')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
            ->label(__('Load Quitto invoices'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (User $record): bool => app(Quitto::class)->enabled() && $record->quitto_customer_id !== null)
            ->action(function (User $record): void {
                try {
                    $result = app(QuittoSync::class)->user($record);
                } catch (QuittoException $exception) {
                    Notification::make()->title(__('Loading the invoices failed'))->body(self::message($exception))->danger()->send();

                    return;
                }

                Notification::make()->title(__(':count invoice(s) loaded from Quitto.', ['count' => $result['stored']]))->success()->send();
            });
    }

    public static function pdf(): Action
    {
        return Action::make('pdf')
            ->label(__('PDF'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(function (QuittoInvoice $record): ?StreamedResponse {
                try {
                    $response = app(QuittoPdf::class)->download($record);
                } catch (QuittoException $exception) {
                    Notification::make()->title(__('The PDF is not available right now. Please try again later.'))->body(self::message($exception))->danger()->send();

                    return null;
                }

                if ($response === null) {
                    Notification::make()->title(__('Quitto no longer has this invoice.'))->warning()->send();
                }

                return $response;
            });
    }

    /**
     * Suspending stays manual (KONZEPT 5.4): the user page has the suspend actions of plans and accounts.
     */
    public static function openUser(): Action
    {
        return Action::make('user')
            ->label(fn (QuittoInvoice $record): string => $record->state() === QuittoInvoiceState::Overdue ? __('Suspend plan or access') : __('Open user'))
            ->icon(fn (QuittoInvoice $record): string => $record->state() === QuittoInvoiceState::Overdue ? 'heroicon-o-no-symbol' : 'heroicon-o-user')
            ->color(fn (QuittoInvoice $record): string => $record->state() === QuittoInvoiceState::Overdue ? 'danger' : 'gray')
            ->url(fn (QuittoInvoice $record): string => UserResource::getUrl('edit', ['record' => $record->user_id]));
    }

    /**
     * Quitto is only searched when the modal opens (the closures run then), not on every page load.
     *
     * @return list<Radio|TextInput>
     */
    private static function linkSchema(User $user): array
    {
        return [
            Radio::make('choice')
                ->label(__('Quitto customer'))
                ->options(fn (): array => self::choices($user)['options'])
                ->descriptions(fn (): array => self::choices($user)['descriptions'])
                ->disableOptionWhen(fn (string $value): bool => in_array($value, self::choices($user)['disabled'], true))
                ->default(fn (): ?string => self::choices($user)['default'])
                ->helperText(fn (): ?string => self::choices($user)['helper'])
                ->required()
                ->live(),
            TextInput::make('customer_id')
                ->label(__('Customer ID in Quitto'))
                ->integer()
                ->minValue(1)
                ->required(fn (Get $get): bool => $get('choice') === 'id')
                ->visible(fn (Get $get): bool => $get('choice') === 'id'),
        ];
    }

    /**
     * Options of the link form: the matching customers (those linked to another user disabled),
     * a new customer or an ID entered by hand.
     *
     * @return array{options: array<string, string>, descriptions: array<string, string>, disabled: list<string>, default: string|null, helper: string|null}
     */
    private static function choices(User $user): array
    {
        $result = self::candidates($user);
        $options = [];
        $descriptions = [];
        $disabled = [];

        foreach ($result['candidates'] as $candidate) {
            $customer = $candidate['customer'];
            $id = (string) $customer['id'];
            $options[$id] = trim(sprintf('%s (#%s)', $customer['display_name'] ?? $customer['contact_name'] ?? '', $id));
            $parts = array_filter([
                $customer['email'] ?? null,
                filled($customer['external_ref'] ?? null) ? __('Reference :ref', ['ref' => $customer['external_ref']]) : null,
                $candidate['match'] === 'external_ref' ? __('found by the external reference') : __('found by the email address'),
                ($customer['archived'] ?? false) ? __('archived') : null,
            ]);

            if ($candidate['linked_user_id'] !== null) {
                $parts[] = __('linked to another user');
                $disabled[] = $id;
            }

            $descriptions[$id] = implode(' · ', $parts);
        }

        $options['new'] = (string) __('Create a new customer in Quitto');
        $options['id'] = (string) __('Enter a customer ID');

        return [
            'options' => $options,
            'descriptions' => $descriptions,
            'disabled' => $disabled,
            'default' => Arr::first(array_keys($options), fn (string $key): bool => ! in_array($key, $disabled, true)),
            'helper' => match (true) {
                $result['error'] !== null => (string) __('Quitto could not be searched: :message', ['message' => $result['error']]),
                $result['candidates'] === [] => (string) __('No matching customer found.'),
                default => null,
            },
        ];
    }

    /**
     * @return array{candidates: list<array{customer: array<string, mixed>, match: string, linked_user_id: int|null}>, error: string|null}
     */
    private static function candidates(User $user): array
    {
        // Once per request and user (the closure's variables are part of the key): the form is built more than once.
        return once(function () use ($user): array {
            try {
                return ['candidates' => app(QuittoCustomers::class)->candidates($user), 'error' => null];
            } catch (QuittoException $exception) {
                return ['candidates' => [], 'error' => self::message($exception)];
            }
        });
    }

    private static function message(QuittoException $exception): string
    {
        $errors = collect($exception->errors)->flatten()->filter(fn (mixed $error): bool => is_string($error))->implode(' ');

        return trim($exception->getMessage().' '.$errors);
    }
}
