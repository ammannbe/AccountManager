<?php

namespace App\Providers;

use App\Auth\OidcProvider;
use App\Auth\Permissions;
use App\Connectors\ConnectorRegistry;
use App\Identity\IdentityProvider;
use App\Identity\ManualIdentityProvider;
use App\Identity\PocketIdProvider;
use App\Models\User;
use App\Quitto\QuittoClient;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ConnectorRegistry::class);

        $this->app->bind(IdentityProvider::class, fn (): IdentityProvider => match (config('identity.driver')) {
            'pocket-id' => new PocketIdProvider(
                url: (string) config('identity.pocket_id.url'),
                apiKey: (string) config('identity.pocket_id.api_key'),
                loginCodeTtl: (string) config('identity.pocket_id.login_code_ttl'),
                timeout: (int) config('identity.pocket_id.timeout'),
                apiVersion: (string) config('identity.pocket_id.api_version'),
            ),
            default => new ManualIdentityProvider,
        });

        $this->app->bind(QuittoClient::class, fn (): QuittoClient => new QuittoClient(
            baseUrl: (string) config('quitto.url'),
            token: (string) config('quitto.token'),
            timeout: (int) config('quitto.timeout', 15),
        ));
    }

    public function boot(): void
    {
        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('oidc', OidcProvider::class);
        });

        Permissions::register();

        // Filament names a field in its validation messages by the label with a lowercased first letter
        // ("the food field is required"). German labels are nouns and stay capitalised ("Das Feld Name muss
        // ausgefüllt werden"), so German uses the label as it is; a validationAttribute() on a field still wins.
        // Labels Filament derives from a name ("Created at") or that are plain strings pass through the
        // translator as well; a text without an entry in lang/de.json stays as it is.
        Field::configureUsing(function (Field $field): void {
            $field->translateLabel();
            $field->validationAttribute(function (Field $component): ?string {
                if (! str_starts_with(app()->getLocale(), 'de')) {
                    return null;
                }

                $label = $component->getLabel();

                return $label instanceof Htmlable ? null : (string) $label;
            });
        });

        foreach ([Entry::class, Column::class, BaseFilter::class] as $component) {
            $component::configureUsing(fn ($instance) => $instance->translateLabel());
        }

        FilamentTimezone::set(config('app.display_timezone'));

        $this->useBaseLanguage($this->app->getLocale());
        Event::listen(fn (LocaleUpdated $event) => $this->useBaseLanguage($event->locale));

        // Persons without an address are only listed: every mail to them is skipped, never an error.
        Event::listen(fn (NotificationSending $event): ?bool => $event->channel === 'mail'
            && $event->notifiable instanceof User
            && ! $event->notifiable->hasEmail() ? false : null);
    }

    /**
     * Regional locales without own translations (e.g. APP_LOCALE=de_CH) use the
     * base language: JSON keys never fall back, so lang/de.json and Filament's de
     * would be skipped and everything shown in English.
     */
    private function useBaseLanguage(string $locale): void
    {
        $base = strtok(str_replace('-', '_', $locale), '_');

        if ($base !== false && $base !== $locale && ! is_file(lang_path("{$locale}.json")) && is_file(lang_path("{$base}.json"))) {
            $this->app->setLocale($base);
        }
    }
}
