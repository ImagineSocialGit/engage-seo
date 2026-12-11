# Selected-Client Composer Packages

## Purpose

Engage SEO keeps the generic platform install small and reusable. Code that is genuinely relevant only to a subset of clients may live in a private Composer package installed by those selected client repositories instead of being shipped in every Engage SEO deployment.

This is intended for real runtime isolation, not merely hiding an installed Feature behind a configuration flag.

Examples include:

```text
mortgage-specific calculators
mortgage-specific provider integrations
pet-specific runtime integrations
other vertical-only application code or assets
```

Generic capabilities such as Services, Locations, Blog, rendering, SEO, accessibility, and client loading remain in the platform.

## Client dependency ownership

A client repository may optionally own:

```text
client/{CLIENT_KEY}/composer.json
client/{CLIENT_KEY}/composer.lock
client/{CLIENT_KEY}/config/client_packages.php
```

The client `composer.lock` is part of the deployment contract and should be committed. It pins the exact package revisions paired with that client.

The nested client vendor directory is runtime output and must not be committed:

```text
client/{CLIENT_KEY}/vendor/
```

Clients that need no external package do not need a `composer.json` at all.

## Runtime loading

When a selected client has a `composer.json`, Engage SEO requires that client's Composer autoloader before loading client PHP configuration.

After client configuration is merged, the platform reads:

```php
client/{CLIENT_KEY}/config/client_packages.php

return [
    'providers' => [
        Vendor\\Package\\PackageServiceProvider::class,
    ],
];
```

Each configured class must exist and extend Laravel's `ServiceProvider`.

Package providers register before `FeatureManager` validates and registers enabled Features. That lets a package contribute documented platform extensions such as Feature registry entries before the selected client's Feature choices are resolved.

## Package-owned environment keys

Private packages may need selected-client credentials without teaching the generic platform about each provider. A selected client declares those keys alongside its package providers:

```php
client/{CLIENT_KEY}/config/client_packages.php

return [
    'providers' => [
        Vendor\\Package\\PackageServiceProvider::class,
    ],

    'environment_keys' => [
        'ENGAGE_SEO_EXAMPLE_PROVIDER_KEY',
    ],
];
```

Package-declared keys must start with `ENGAGE_SEO_` and contain only uppercase letters, numbers, and underscores. This namespace rule prevents a package from taking ownership of process-level Laravel variables such as `APP_ENV`, `APP_KEY`, `CLIENT_KEY`, `DB_HOST`, or queue/cache drivers.

Declared package keys become part of the selected-client `.env` allowlist for that client only. They are cleared before the selected client's `.env` is loaded just like the platform's built-in client-owned keys. They are also included in setup validation and root/client ownership checks.

Native Forms signing and shared human-verification environment keys are built-in selected-client-owned keys, rather than requiring a package declaration in each client repository. Store their values only in the selected client's protected `.env`; root-level values are not inherited. Existing sites that previously supplied these keys at root must move them to the appropriate selected-client environment before upgrading. Active native Forms bindings register the `forms.external_intake` signing consumer; the runtime proof reads the same `engage_core` configuration as the Forms HTTP client.

The package itself remains responsible for deciding whether a declared credential is actually required for the selected configuration. Do not put secrets in `config/client_packages.php`; declare only the environment variable name there and keep the real value in the selected client's uncommitted `.env`.

## Private GitHub repositories

Private GitHub repositories may be referenced through a Composer VCS repository, for example:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "git@github.com:ImagineSocialGit/engage-seo-vertical-mortgage.git"
        }
    ]
}
```

Local development can use the developer's normal GitHub credentials or Composer GitHub token. Staging and production should use an appropriate read-only deployment credential.

Repository authentication is deployment infrastructure. Do not put GitHub credentials or private keys in client PHP config or committed environment files.

## Package boundaries

A selected-client package should extend documented Engage SEO seams instead of reaching into unrelated private implementation details.

Good package extension points include:

```text
Feature registration
reusable section registration
setup validation contributors
SEO contributors
views owned by the package
package-owned configuration
package-owned frontend assets
```

Do not move client-specific copy, branding, destination URLs, credentials, or secrets into a reusable Vertical package.

An internal package installed beneath a client repository should also avoid installing a second Laravel framework dependency tree. The Engage SEO host supplies Laravel and the documented Engage SEO contracts; the package supplies only its own runtime code and assets.

## Initial installation and locked installs

When a client gets its first Composer package and does not yet have a `composer.lock`, run a full update from that client repository:

```bash
cd client/{CLIENT_KEY}
composer update
```

That creates the initial `composer.lock`. Commit the lock file in the client repository.

Once a lock file exists, targeted dependency changes may use normal Composer update commands such as:

```bash
composer update vendor/package --with-dependencies
```

Normal staging/production deployment should install exactly what the committed lock file specifies:

```bash
cd client/{CLIENT_KEY}
composer install --no-dev --prefer-dist --optimize-autoloader
```

The exact deployment automation that invokes the selected client's Composer install belongs in the deployment workflow and should be kept aligned with the current Engage Core/Engage SEO operations contract rather than duplicated ad hoc.

## Local package development

Do not require a commit, GitHub push, and Composer update for every local edit to a reusable package.

Engage SEO provides a local-only development link workflow that temporarily replaces the selected client's Composer-installed package directory with a symlink to a local package checkout while leaving the client's committed `composer.json` and `composer.lock` unchanged.

For example:

```bash
cd /var/www/engage-seo

./scripts/dev-link-package.sh \
    engage-seo/vertical-mortgage \
    /var/www/engage-seo-vertical-mortgage
```

The script:

- runs only when the root `APP_ENV` resolves to `local`;
- uses the selected root `CLIENT_KEY` unless an explicit matching client key is supplied;
- verifies that the client actually requires the requested package;
- verifies that the local package `composer.json` declares the same package name;
- requires the normal Composer-managed package to be installed first;
- replaces only that installed package directory with a symlink to the local checkout;
- does not rewrite the client's `composer.json` or `composer.lock`;
- clears compiled Blade views after linking.

While linked, ordinary PHP, Blade, CSS, and JavaScript edits that are read from the package checkout are available to the selected client without pushing Git or running Composer again.

The current Mortgage Calculator package reads its CSS and JavaScript directly from the package at render time, so calculator CSS/JavaScript edits require only a browser refresh after the local package is linked. They do not require a root Vite build.

If a package changes its own Composer dependency or autoload contract, treat that as a dependency change rather than a normal source edit: restore the Composer-managed package, update the client's dependency normally, and then link the local checkout again.

To restore the exact Composer-managed revision pinned in the selected client's lock file:

```bash
./scripts/dev-unlink-package.sh engage-seo/vertical-mortgage
```

Before replacing the symlink, the unlink script verifies that the locked source repository is readable. It then uses Composer `reinstall` so the committed lock file remains authoritative. The script verifies that `composer.lock` did not change during the restore.

Local package links are development state only. Never create or rely on these symlinks in staging or production.

## Frontend assets

Small package-specific assets may remain physically inside the private package and render only when the package section is used. This keeps unrelated client deployments from carrying vertical-only CSS or JavaScript.

If package frontend assets become large or numerous, add a documented host build/publish seam rather than importing optional private package assets unconditionally into the root Vite bundle.

## Testing boundary

The platform tests the generic selected-client package loader and provider contract.

Each private package owns tests for its own reusable behavior. Client repositories should not add tests that freeze client-facing copy.
## Read-only package lifecycle evidence (batch 10D3)

SEO provides a source-level audit through its own `scripts/package.sh` command:

```bash
cd /var/www/engage-seo
./scripts/package.sh audit CLIENT_KEY
./scripts/package.sh audit CLIENT_KEY --json
./scripts/package.sh audit CLIENT_KEY --source /var/www/engage-seo-nonprofit
```

`--source` is repeatable and checks explicitly supplied package checkouts against
client Composer requirements. The command reports the presence and structural
validity of `composer.json`, `composer.lock`, locked package entries, client vendor
autoload and runtime package paths (with development-only dependencies allowed to
be absent from `composer install --no-dev`), and client PHP configuration file
presence. When
source metadata exists, it checks Composer/descriptor identity and declared
SEO platform suitability. It never executes PHP configuration to infer
providers, or selects a client by reading its `.env`.

SEO's client configuration is PHP, not a generated JSON registration manifest.
`config/client_packages.php`, feature selection, vertical defaults, and
migration registration therefore remain **not evaluated** in this source-level
audit. Their existence is not proof of activation or readiness. The existing
`ClientPackageLoader`, `FeatureManager`, `VerticalManager`, bootstrap commands
and setup validation remain authoritative for runtime state. The audit does not
invoke Composer, update lockfiles, load providers, modify environments,
activate features, migrate schemas, or deploy applications. A missing lock,
client autoloader or required package path is a structural error, not a repair
request. A package without an optional `engage-package.json` descriptor may be
valid legacy source and is reported with a warning rather than invented metadata.

`./scripts/dev-link-package.sh` and `./scripts/dev-unlink-package.sh` remain
local-only editing tools. Production selected-client dependencies continue to
be pinned by committed Composer locks; operational installation/provisioning
will be coordinated by Infrastructure after the relevant platform contracts
have been verified.

## Internal credential inspection

The selected feature or package registers its own internal credential definition
with `SeoCredentialInstallationRegistry`. That definition owns activation,
effective configuration path, identity field, destination platform and the
three selected-client environment keys. `engage:credential-recipient:inspect`
projects the existing `SeoCredentialInstallationContract` into the legacy
pairing-report shape rather than rediscovering Forms or optional package
configuration. An absent declaration fails closed; an explicitly inactive
registered declaration reports `not_required`. Neither report authorizes writes.

The requested definition alone determines capability-specific inspection. The
selected-client environment file and ownership catalogue still must be safe;
these are shared runtime prerequisites. An owner may set `selectionValid: false`
when its activation configuration is malformed. That owner's inspection blocks,
and complete runtime inventory blocks rather than silently omitting it, while
another owner's inspection does not validate the malformed peer declaration.

The recipient review now uses the same persisted/effective assignment checks as
installation: a nonempty runtime value without a selected-client assignment, a
mismatched destination or caller, and a signing secret outside the existing
64-character internal credential contract are blockers. No automatic migration,
rotation or reassignment is authorized. Legacy reports remain redacted; blocked
reports make no positive assignment-verification claim.


### Shared public human verification

Forms and optional donation checkout consume SEO's shared `App\Support\HumanVerification` service. Neither requires the other. The legacy `site_forms.turnstile` configuration path and existing selected-client Turnstile environment keys are compatibility identifiers, not feature-selection dependencies. Existing branded templates and older package verifier calls remain supported. No raw challenge token is sent to Core.

A selected active consumer declares a dependency on the shared deployment declaration through `SeoDeploymentPlanRegistry`. Only selected consumers activate it; two consumers emit one `human_verification` owner, one `human_verification.turnstile_setup` step and one key pair. The Forms signing keys and donation signing keys retain separate owners and setup steps. Infrastructure's old Forms-owned provider fulfillment must be updated to consume the new shared declaration before staging promotion; no credential rotation or client config migration is implied.
