# AccountManager

Central account portal («Konto») for self-hosted services: one login through an OpenID Connect provider ([Pocket ID](https://pocket-id.org)), a catalog of services, self-registration per service with email confirmation, access requests and approvals, and the sync of the provider's groups.

Households shared across apps (members, roles, invitations, signed webhooks and an API for the apps, see [docs/HOUSEHOLDS-API.md](docs/HOUSEHOLDS-API.md)). Entitlements for the apps: features per service, plans and subscriptions assigned by admins, direct grants, admin rights, signed `entitlements.changed` and `user.deleted` webhooks and an API (see [docs/ENTITLEMENTS-API.md](docs/ENTITLEMENTS-API.md)). Invoices for paid plans with a Swiss QR-bill payment part (PDF by mail, payments marked by hand, overdue notices and one reminder; configured through `BILLING_*` in `.env`, off until the creditor IBAN is set; `BILLING_ENABLED=false` hides invoices completely). Invoices written in [Quitto](https://quitto.ch) for linked users: customer linking, webhooks and an hourly sync, shown in the portal with the PDF proxied (`QUITTO_*`, see [docs/QUITTO.md](docs/QUITTO.md)). Users per service: the apps report their users, also local ones, for an overview of who is linked (see [docs/SERVICE-USERS-API.md](docs/SERVICE-USERS-API.md)). Moderators in three levels (invite, manage persons and grant released services, delete persons) next to the admins, with an audit log of the person area. Invitations by link: admins and moderators create a link without an address and send it themselves; the invited person confirms an email address and gets the account with the chosen services right away (expiring, single use, pruned when unused). Persons have first and last name and a username `vorname.nachname` (generated, only admins override it) that is used as the login name at the identity provider. Announcements for the apps: news, notices and maintenance in German and English for all or selected services, with channels per announcement (in-app, banner, push, email), scheduling, a preview, a delivery log, an API and signed `announcements.changed` webhooks (see [docs/ANNOUNCEMENTS-API.md](docs/ANNOUNCEMENTS-API.md)). Connectors for external services: Emby managed directly through its API (users created with the person's username and a template user, disabled on suspend, the password set by the person in the portal, the Emby users listed per service; see [docs/emby.md](docs/emby.md)), Vaultwarden through its admin API (invitation or link by the verified address, disabled on suspend and removal, never deleted automatically, an explicit admin action to delete a vault; access through the group of the Pocket ID client; see [docs/vaultwarden.md](docs/vaultwarden.md)), manual steps mailed to the admins, and Nextcloud/Forgejo through OIDC with group restriction (see [docs/nextcloud-forgejo.md](docs/nextcloud-forgejo.md)). See [docs/KONZEPT.md](docs/KONZEPT.md) (German).

Built with Laravel and Filament. See [AGENTS.md](AGENTS.md) for the architecture.

## Development

Requires [DDEV](https://ddev.com).

```bash
ddev start
ddev composer install
ddev npm install && ddev npm run build
ddev artisan key:generate
ddev artisan migrate
ddev artisan accounts:make-admin you@example.com --password
```

## License

See [LICENSE](LICENSE).
