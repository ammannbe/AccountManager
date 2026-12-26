<?php

namespace App\Quitto;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Links users to customers in Quitto (docs/QUITTO.md). A customer belongs to one user at most;
 * its external_ref is the user's (Quitto::externalRef(), e.g. konto-42).
 */
class QuittoCustomers
{
    public function __construct(private Quitto $quitto, private QuittoClient $client, private QuittoSync $sync) {}

    /**
     * Customers that fit the user: the one with the user's external_ref, otherwise those with the
     * user's email address (if any). Each with how it matched and the user it is linked to already (if any).
     *
     * @return list<array{customer: array<string, mixed>, match: 'external_ref'|'email', linked_user_id: int|null}>
     */
    public function candidates(User $user): array
    {
        $customers = $this->client->customers(['external_ref' => $this->quitto->externalRef($user)]);
        $match = 'external_ref';

        // Persons without an address are only found by the external_ref.
        if ($customers === [] && $user->hasEmail()) {
            $customers = $this->client->customers(['email' => $user->email]);
            $match = 'email';
        }

        $linked = User::query()
            ->whereIn('quitto_customer_id', array_map(fn (array $customer): int => (int) $customer['id'], $customers))
            ->pluck('id', 'quitto_customer_id');

        return array_map(fn (array $customer): array => [
            'customer' => $customer,
            'match' => $match,
            'linked_user_id' => isset($linked[(int) $customer['id']]) ? (int) $linked[(int) $customer['id']] : null,
        ], $customers);
    }

    /**
     * Links the user to an existing customer, sets its external_ref if it has none and loads its
     * invoices. Returns warnings for steps that failed without blocking the link.
     *
     * @return list<string>
     */
    public function link(User $user, int $customerId): array
    {
        $customer = $this->client->customer($customerId) ?? throw new QuittoException(__('Quitto does not know the customer :id.', ['id' => $customerId]));
        $warnings = [];

        if (blank($customer['external_ref'] ?? null)) {
            try {
                $this->client->updateCustomer($customerId, ['external_ref' => $this->quitto->externalRef($user)]);
            } catch (QuittoException $exception) {
                $warnings[] = __('The external reference could not be set in Quitto: :message', ['message' => $exception->getMessage()]);
            }
        }

        return [...$warnings, ...$this->attach($user, $customerId)];
    }

    /**
     * Creates a customer from the user's name, email and billing address (with the external_ref)
     * and links it. If Quitto has a customer with the external_ref already, that one is linked.
     *
     * @return list<string>
     */
    public function create(User $user): array
    {
        $externalRef = $this->quitto->externalRef($user);
        $existing = $this->client->customers(['external_ref' => $externalRef]);

        if ($existing !== []) {
            return $this->attach($user, (int) $existing[0]['id']);
        }

        $customer = $this->client->createCustomer($this->customerData($user));

        return $this->attach($user, (int) $customer['id']);
    }

    /**
     * Removes the link and the local copies of the invoices (they stay in Quitto).
     */
    public function unlink(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->quittoInvoices()->delete();
            $user->quitto_customer_id = null;
            $user->save();
        });
    }

    /**
     * Fields of a new Quitto customer: contact and address name, email, address and external_ref.
     * Quitto has no country field; the address is meant for Swiss and Liechtenstein customers.
     *
     * @return array<string, string>
     */
    public function customerData(User $user): array
    {
        $recipient = $user->billingRecipient();

        return array_filter([
            'contact_name' => $user->name,
            'name' => $recipient['name'],
            'email' => $user->email,
            'street' => $recipient['street'],
            'zip' => $recipient['postal_code'],
            'city' => $recipient['city'],
            'external_ref' => $this->quitto->externalRef($user),
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return list<string>
     */
    private function attach(User $user, int $customerId): array
    {
        $other = User::query()->where('quitto_customer_id', $customerId)->whereKeyNot($user->getKey())->first();

        if ($other !== null) {
            throw new QuittoException(__('The Quitto customer :id is linked to :email already.', ['id' => $customerId, 'email' => $other->adminLabel()]));
        }

        DB::transaction(function () use ($user, $customerId): void {
            if ($user->quitto_customer_id !== $customerId) {
                $user->quittoInvoices()->delete();
            }

            $user->quitto_customer_id = $customerId;
            $user->save();
        });

        try {
            $this->sync->user($user);
        } catch (QuittoException $exception) {
            return [__('The invoices could not be loaded yet (the nightly full sync tries again): :message', ['message' => $exception->getMessage()])];
        }

        return [];
    }
}
