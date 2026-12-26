<?php

namespace Tests\Feature;

use App\Accounts\UsernameGenerator;
use App\Accounts\UsernameSuggestion;
use App\Identity\IdentityUser;
use App\Models\User;
use App\Rules\UsernameRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UsernameGeneratorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
    }

    private function generator(): UsernameGenerator
    {
        return app(UsernameGenerator::class);
    }

    /**
     * @return array<string, array{string|null, string|null, string|null}>
     */
    public static function names(): array
    {
        return [
            'plain' => ['Anna', 'Muster', 'anna.muster'],
            'upper case' => ['ANNA', 'MUSTER', 'anna.muster'],
            'umlauts' => ['Jürg', 'Müller', 'juerg.mueller'],
            'more umlauts' => ['Björn', 'Gärtner', 'bjoern.gaertner'],
            'upper case umlauts' => ['ÖZGÜR', 'ÄBI', 'oezguer.aebi'],
            'sharp s' => ['Grete', 'Strauß', 'grete.strauss'],
            'french accents' => ['Hélène', 'Bérard', 'helene.berard'],
            'grave and circumflex' => ['Gisèle', 'Lefèvre', 'gisele.lefevre'],
            'diaeresis e' => ['Noël', 'Citroën', 'noel.citroen'],
            'a with accents' => ['Françoise', 'Dupré', 'francoise.dupre'],
            'cedilla and circumflex' => ['Benoît', 'Ançay', 'benoit.ancay'],
            'i and o' => ['Anaïs', 'Côté', 'anais.cote'],
            'u accents' => ['Raoûl', 'Dùpont', 'raoul.dupont'],
            'tilde' => ['Iñigo', 'Peña', 'inigo.pena'],
            'nordic' => ['Søren', 'Åberg', 'soren.aberg'],
            'ascii fallback' => ['Łukasz', 'Dvořák', 'lukasz.dvorak'],
            'second first name dropped' => ['Anna Maria', 'Muster', 'anna.muster'],
            'hyphenated first name stays' => ['Hans-Peter', 'Meier', 'hans-peter.meier'],
            'last name tokens joined' => ['Jan', 'van der Berg', 'jan.van-der-berg'],
            'double last name' => ['Eva', 'Müller-Meier', 'eva.mueller-meier'],
            'double last name with spaces' => ['Eva', 'Müller - Meier', 'eva.mueller-meier'],
            'apostrophe' => ['Sean', "O'Brien", 'sean.obrien'],
            'typographic apostrophe' => ['Lucia', 'D’Amico', 'lucia.damico'],
            'dot in a part' => ['Thomas', 'St. John', 'thomas.st-john'],
            'dots in the first name' => ['J.R.', 'Ewing', 'jr.ewing'],
            'surrounding spaces' => ['  Anna ', '  Muster  ', 'anna.muster'],
            'tabs and double spaces' => ["Anna\tMaria", "von  der\tAa", 'anna.von-der-aa'],
            'digits' => ['Anna2', 'Muster', 'anna2.muster'],
            'emoji dropped' => ['Anna🙂', 'Muster', 'anna.muster'],
            'symbols dropped' => ['An&na', 'Mus(ter)', 'anna.muster'],
            'only symbols' => ['???', 'Muster', null],
            'empty first' => ['', 'Muster', null],
            'empty last' => ['Anna', '', null],
            'null' => [null, null, null],
            'leading hyphen' => ['-Anna', 'Muster-', 'anna.muster'],
        ];
    }

    #[DataProvider('names')]
    public function test_it_generates_the_username(?string $first, ?string $last, ?string $expected): void
    {
        $username = $this->generator()->generate($first, $last);

        $this->assertSame($expected, $username);

        if ($username !== null && mb_strlen($username) >= 3) {
            $this->assertMatchesRegularExpression(UsernameGenerator::PATTERN, $username);
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function formats(): array
    {
        return [
            'generated' => ['anna.muster', true],
            'hyphen and underscore' => ['anna_maria-muster', true],
            'digits' => ['a1.b2', true],
            'shortest' => ['abc', true],
            'too short' => ['ab', false],
            'longest' => [str_repeat('a', 25).'.'.str_repeat('b', 24), true],
            'too long' => [str_repeat('a', 25).'.'.str_repeat('b', 25), false],
            'upper case' => ['Anna.Muster', false],
            'double dot' => ['anna..muster', false],
            'leading dot' => ['.anna', false],
            'trailing hyphen' => ['anna-', false],
            'at sign' => ['anna@muster', false],
            'space' => ['anna muster', false],
            'umlaut' => ['jürg.müller', false],
            'reserved' => ['admin', false],
            'reserved no-reply' => ['no-reply', false],
            'reserved konto' => ['konto', false],
        ];
    }

    #[DataProvider('formats')]
    public function test_the_rules_check_format_length_and_reserved_names(string $username, bool $valid): void
    {
        $this->assertSame($valid, UsernameRules::problem($username) === null, (string) UsernameRules::problem($username));
    }

    public function test_reserved_names_come_from_the_config(): void
    {
        config(['identity.usernames.reserved' => ['anna.muster']]);

        $this->assertTrue(UsernameRules::reserved('Anna.Muster'));
        $this->assertFalse(UsernameRules::reserved('admin'));
        $this->assertSame(UsernameSuggestion::INVALID, $this->generator()->suggest('Anna', 'Muster')->status);
    }

    public function test_a_very_long_name_is_refused_instead_of_cut(): void
    {
        $suggestion = $this->generator()->suggest('Maximiliane', 'von und zu Hohenberg-Schwarzenfeld-Lichtenstein');

        $this->assertSame(UsernameSuggestion::INVALID, $suggestion->status);
        $this->assertNull(UsernameRules::problem('maximiliane.muster'));
        $this->assertStringContainsString('50', $suggestion->message);
    }

    public function test_incomplete_and_unusable_names_give_no_suggestion(): void
    {
        $this->assertSame(UsernameSuggestion::INCOMPLETE, $this->generator()->suggest('Anna', null)->status);
        $this->assertSame(UsernameSuggestion::INVALID, $this->generator()->suggest('???', 'Muster')->status);
        // The shortest generated name has three characters; the limit comes from the config.
        $this->assertTrue($this->generator()->suggest('A', 'B')->available());
        config(['identity.usernames.min' => 4]);
        $this->assertSame(UsernameSuggestion::INVALID, $this->generator()->suggest('A', 'B')->status);
    }

    public function test_a_taken_username_is_reported_without_a_suffix(): void
    {
        $owner = User::factory()->create(['first_name' => 'Anna', 'last_name' => 'Muster']);
        $owner->username = 'Anna.Muster';
        $owner->save();
        $this->assertSame('anna.muster', $owner->fresh()?->username);

        $suggestion = $this->generator()->suggest('ANNA', 'muster');

        $this->assertSame(UsernameSuggestion::TAKEN, $suggestion->status);
        $this->assertSame('anna.muster', $suggestion->username);
        $this->assertFalse($suggestion->available());
        // The person itself does not count as taken.
        $this->assertTrue($this->generator()->suggest('Anna', 'Muster', $owner)->available());
        $this->assertNotNull($this->generator()->taken('ANNA.MUSTER'));
        $this->assertNull($this->generator()->taken('anna.muster', $owner));
    }

    public function test_usernames_are_unique_in_the_database_whatever_the_case(): void
    {
        $first = User::factory()->create();
        $first->username = 'anna.muster';
        $first->save();

        $second = User::factory()->create();
        $second->username = 'ANNA.MUSTER';

        $this->expectException(UniqueConstraintViolationException::class);
        $second->save();
    }

    public function test_identity_provider_usernames_count_as_taken_except_the_own_identity(): void
    {
        $idp = $this->fakeIdentityProvider();
        $idp->users['idp-9'] = new IdentityUser('idp-9', 'someone@example.test', 'Someone', username: 'Eva.Beispiel');

        $this->assertSame(UsernameSuggestion::TAKEN, $this->generator()->suggest('Eva', 'Beispiel')->status);
        $this->assertStringContainsString('identity provider', $this->generator()->suggest('Eva', 'Beispiel')->message);

        $self = User::factory()->create(['oidc_sub' => 'idp-9']);
        $this->assertTrue($this->generator()->suggest('Eva', 'Beispiel', $self)->available());
    }

    public function test_an_unmanaged_provider_is_not_asked(): void
    {
        $idp = $this->fakeIdentityProvider(manages: false);
        $idp->users['idp-9'] = new IdentityUser('idp-9', 'someone@example.test', 'Someone', username: 'eva.beispiel');

        $this->assertTrue($this->generator()->suggest('Eva', 'Beispiel')->available());
    }

    public function test_the_validation_rule_checks_format_and_availability(): void
    {
        $owner = User::factory()->create();
        $owner->username = 'anna.muster';
        $owner->save();

        $validate = fn (mixed $value, ?User $except = null, bool $check = true) => Validator::make(['username' => $value], ['username' => [new UsernameRules($except, $check)]]);

        $this->assertTrue($validate('ben.muster')->passes());
        $this->assertTrue($validate(null)->passes());
        $this->assertTrue($validate('Anna.Muster', $owner)->passes());
        $this->assertTrue($validate('anna.muster', null, false)->passes());
        $this->assertFalse($validate('Anna.Muster')->passes());
        $this->assertFalse($validate('root')->passes());
        $this->assertFalse($validate('a b')->passes());
        $this->assertFalse($validate(['x'])->passes());
    }

    public function test_display_names_split_only_into_exactly_two_tokens(): void
    {
        $this->assertSame(['Anna', 'Muster'], UsernameGenerator::split('  Anna   Muster '));
        $this->assertNull(UsernameGenerator::split('Anna Maria Muster'));
        $this->assertNull(UsernameGenerator::split('Anna'));
        $this->assertNull(UsernameGenerator::split(null));
    }
}
