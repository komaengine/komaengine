# Release supply chain

Every KomaEngine release is built by one GitHub Actions workflow from one exact
Git commit, for both `linux/amd64` and `linux/arm64`, with pinned build and
runtime images. The release ZIP, the container image, and the evidence that
describes them are signed without any long-lived key, and the signatures are
recorded in Sigstore's public transparency log. This page explains how to check
a download and how the release is produced.

## Verify a release

You need [Cosign](https://docs.sigstore.dev/cosign/system_config/installation/)
3.0 or newer. Every release is signed by the release workflow running for its
own tag, so for version `1.5.0`:

```bash
IDENTITY=https://github.com/komaengine/komaengine/.github/workflows/release.yml@refs/tags/v1.5.0
ISSUER=https://token.actions.githubusercontent.com
```

**Container image.** Verify the image you are about to run. Use the digest from
the release notes when you can, so that what you verify is exactly what you
pull:

```bash
cosign verify ghcr.io/komaengine/komaengine:1.5.0 \
  --certificate-identity "$IDENTITY" --certificate-oidc-issuer "$ISSUER"
```

**Release ZIP.** Download the ZIP and `artifact.sigstore.json` from the release
page, then:

```bash
cosign verify-blob komaengine-YYYYMMDD-HHMMSS.zip \
  --bundle artifact.sigstore.json \
  --certificate-identity "$IDENTITY" --certificate-oidc-issuer "$ISSUER"
```

Compare `sha256sum` (or `shasum -a 256`) of the ZIP with the value in the
release notes as well; the shared-hosting guide checks it again on the server.

**Evidence.** The SBOMs, provenance, and image lock are covered by
`SHA256SUMS`, which is itself signed:

```bash
cosign verify-blob SHA256SUMS \
  --bundle evidence.sigstore.json \
  --certificate-identity "$IDENTITY" --certificate-oidc-issuer "$ISSUER"
sha256sum --check SHA256SUMS
```

If any check fails, do not install the download, and report it through the
[security policy](../SECURITY.md).

## What a release contains

Each GitHub Release carries these files, kept for the life of the release:

| File | What it is |
|---|---|
| `komaengine-YYYYMMDD-HHMMSS.zip` | The flat-file package for shared hosting |
| `artifact.sigstore.json` | Signature bundle for the ZIP |
| `SHA256SUMS`, `evidence.sigstore.json` | Checksums of the evidence files, and their signature bundle |
| `provenance.intoto.json` | in-toto Statement v1 with SLSA Provenance v1, binding the ZIP SHA-256, image digest, source repository and commit, version, build ID, lock hashes, and SBOM hashes |
| `flatfile.spdx.json` | SPDX inventory of the ZIP, including Composer dependencies |
| `npm.spdx.json` | SPDX inventory of the npm build dependencies |
| `image.spdx.json`, `image-amd64.spdx.json`, `image-arm64.spdx.json` | SPDX inventories of the image, including operating-system packages |
| `image-lock.env` | The exact build, runtime, and tool images used |
| `image-index-digest.txt`, `image-digest-amd64.txt`, `image-digest-arm64.txt` | The signed multi-architecture image digest and each platform's digest |
| `image-signature-verification.json` | The workflow's own verification of the image signature |
| `trivy-amd64.json`, `trivy-arm64.json` | Vulnerability scan of each platform image |
| `doctor-amd64.log`, `doctor-arm64.log` | Native install and operational doctor run on each platform |

The images also carry BuildKit SPDX and maximum-mode provenance attestations,
attached to their digests in the registry.

The provenance's build type is
[`https://komaengine.com/build-types/community-release/v1`](https://komaengine.com/build-types/community-release/v1/),
and its source is `https://github.com/komaengine/komaengine` at the release
commit. Releases 1.0.0 and 1.0.1 used an earlier `komaengine.org` build type
and listed an internal repository URI beside the correct public commit
([#4](https://github.com/komaengine/komaengine/issues/4)); their commit,
hashes, and signatures are unaffected, and the verifier checks their evidence
by commit.

## How a release is produced

`.github/workflows/release.yml` runs when a `v*` tag is pushed to
`komaengine/komaengine`. `scripts/release/release-identity.sh` first refuses to
continue unless the tag is a full version, equals `v` plus the `VERSION` file,
and points at the checked-out commit, and unless the signing identity will be
the one documented above. Then:

1. Each architecture is built natively on its own GitHub-hosted runner from that
   commit, installed into a fresh MariaDB-backed container set, and checked
   with the operational doctor.
2. Each platform image is scanned; any critical or high finding with a fix
   available stops the release.
3. The two platform images are assembled into one index and tagged. A stable
   release is tagged `X.Y.Z`, `X.Y`, `X`, and `latest`; a prerelease only
   `X.Y.Z-…`. The index is signed and the signature verified. The workflow also
   proves that an unsigned platform digest does not verify.
4. The ZIP is built from the same commit, inspected, and described by SBOMs and
   provenance that are generated and then independently verified. The ZIP and
   `SHA256SUMS` are signed and verified, and a byte-modified copy of the ZIP is
   shown not to verify.
5. A draft GitHub Release is opened with every file listed above, refusing to
   continue if any is missing or if the changelog has no entry for the version.
   A maintainer publishes it after review.

Run anywhere other than the public repository, the same workflow is a manual
rehearsal: it uses test image names and opens a draft prerelease, and it never
runs for a tag push. No signing key or registry password exists; signing uses
GitHub's OIDC token.

## Locked inputs

| Purpose | Version |
|---|---|
| Front-end build | Node 22.24.0, Debian Bookworm slim |
| Runtime | PHP 8.4.28 FPM, Debian Bookworm |
| PHP compatibility tests | PHP 8.3.37, 8.4.28, and 8.5.13 CLI |
| PHP dependency build | Composer 2.11.3 |
| Primary database | MariaDB 11.8.10 on Ubuntu Noble |
| Compatibility database | MySQL 8.4.11 |
| Optional database UI | Adminer 6.3.1 standalone |
| Browser QA | Playwright 1.63.0 on Ubuntu Noble |
| SBOM generator | Syft 1.52.0 |
| Container vulnerability scan | Trivy 0.74.0 |
| Secret scan | Gitleaks 8.30.1 |
| Workflow lint | actionlint 1.7.12 |
| S3 server for bucket tests (test only) | versitygw 1.12.0 (Apache-2.0) |

Each entry is a readable version plus its multi-architecture manifest digest in
`scripts/release/image-lock.env`. `tests/Release/image-pins-smoke.sh` enforces
that the Dockerfiles and Compose files match the lock and that no trusted path
uses a `latest` or other mutable tag; its scanner fails closed on tool errors.
The S3 test server runs only in `KOMA_TEST_S3=1` test runs and is never part
of a release.

## Vulnerability scan gate

The release workflow scans each native image with the pinned Trivy and fails on
any critical or high finding for which a fix exists. Findings with no fix
available do not fail the gate.

`tests/Release/image-scan-smoke.sh` applies the same gate locally to the image
built from an exact commit, and fails if its options drift from the workflow's.
It builds that image without the local build cache, as the release runners do,
so a cached `apt-get upgrade` layer cannot hide or invent a Debian finding.
Run it before relying on a pin and before tagging a release. The runtime stage
installs Debian's published updates when it is built, so a fix Debian has
shipped reaches the next build without a new pin, and two builds of the same
commit can contain different Debian package versions; each release's image
SBOM records the exact ones. A finding fixed outside Debian, such as in a
Composer package or in PHP itself, still fails the gate until the lock or pin
is updated. Set `KOMA_TEST_IMAGE` to scan an image that already exists
locally.

The local run covers the machine's own architecture only, and neither gate
scans the database, Adminer, or build-stage images.

## PHP dependencies

`composer.lock` fixes every PHP package. Release builds install them from
dist archives only (`scripts/release/assert-dist-vendor.php`) and run Composer
with `--no-scripts`. `composer audit --locked --no-dev` must pass in the
release workflow and in `tests/Release/inspect-artifact.sh`. Because the audit
lists some advisories days late, each production package is also checked
against the advisories published in its own GitHub repository before a tag.

From 1.4.0 the ZIP and the image include the Amazon S3 SDK, for optional
bucket media storage:

| Package | Licence | Advisories published in |
|---|---|---|
| `league/flysystem-aws-s3-v3` | MIT | `thephpleague/flysystem` |
| `aws/aws-sdk-php` | Apache-2.0 | `aws/aws-sdk-php` |
| `aws/aws-crt-php` | Apache-2.0 | `awslabs/aws-crt-php` |
| `mtdowling/jmespath.php` | MIT | `jmespath/jmespath.php` |
| `symfony/filesystem` | MIT | `symfony/symfony` |

The SDK covers every AWS service, and KomaEngine needs only S3. The SDK's own
Composer script that removes the others cannot run under `--no-scripts`, so
the flat-file builder and the `Dockerfile` run
`scripts/release/trim-aws-sdk.php` after installing and before writing the
class map. It removes the folders the SDK's script would remove for `S3`: it
keeps the services the SDK never removes (KMS, SSO, SSO OIDC, STS, and
Sign-In), the shared code and data, and the SDK's `LICENSE` and `NOTICE`.
`inspect-artifact.sh` fails a ZIP whose SDK is not trimmed, unpacks the ZIP
with the one-click updater's own extractor and core package limits, and has
the packaged SDK build a signed S3 request without sending it. The test image
installs the whole SDK.

From 1.5.0 the ZIP and the image include one font, which PHP uses to draw a
text watermark. Browsers never load it.

| File | Licence | Source |
|---|---|---|
| `resources/fonts/NotoSans-Bold.ttf`, unchanged | SIL Open Font License 1.1, in `NotoSans-LICENSE.txt` beside it | `notofonts/notofonts.github.io` at commit `28b15b4b43b7bed62b5cf6e6b0b5ff5846270535`, SHA-256 `87cb2d84472a7d66da659ee47b6cdb9552326e8c128245231f191b6ac72529d9` |

## Updating a pin

1. Select a specific upstream patch version from the publisher's official
   registry or release page. Never select `latest`.
2. Resolve the tag's multi-architecture manifest digest with
   `docker buildx imagetools inspect IMAGE:VERSION`.
3. Update the tag and digest in `scripts/release/image-lock.env` and every
   Dockerfile or Compose location enforced by the pin smoke.
4. Run:

   ```bash
   tests/Release/image-pins-smoke.sh --resolve
   tests/Release/image-scan-smoke.sh
   docker compose --env-file ../koma.docker.env up -d --build --wait
   docker compose --env-file ../koma.docker.env exec app \
     gosu www-data php artisan koma:doctor --mode=operational
   ```

5. Run the PHP and release tests affected by that image. A runtime or builder
   pin is accepted only after a release rehearsal passes natively on both
   `linux/amd64` and `linux/arm64`; an emulated local build is diagnostics, not
   architecture acceptance.

Upgrade and rollback drills preserve each historical application tree but
replace the older Dockerfile's mutable Node, PHP, and Composer build references
inside its disposable export. The replacement is strict and fails if the known
historical lines or current locked lines are not present; it never edits a Git
object or the working checkout.

## Checking the tooling

- `tests/Release/release-workflow-smoke.sh` checks the release identity rules
  against throwaway repositories, static safety properties of the workflow
  (pinned actions, read-only default permissions, draft-only releases, no
  secrets beyond `GITHUB_TOKEN`), and runs actionlint.
- `tests/Release/supply-chain-workflow-smoke.sh` runs the workflow's real
  image-assembly step against valid, malformed, and failed registry responses.
- `tests/Release/supply-chain-smoke.sh` generates and verifies local evidence
  for an exact commit, and proves that byte-tampered artifacts and
  checksum-updated but mismatched provenance are rejected.

To generate and verify evidence yourself for an exact committed tree:

```bash
scripts/release/generate-supply-chain.sh \
  --source-ref FULL_COMMIT \
  --source-uri https://github.com/komaengine/komaengine \
  --artifact /path/to/komaengine.zip \
  --image komaengine:exact-test \
  --output /safe/output/evidence

scripts/release/verify-supply-chain.sh \
  --source-ref FULL_COMMIT \
  --source-uri https://github.com/komaengine/komaengine \
  --artifact /path/to/komaengine.zip \
  --image komaengine:exact-test \
  --evidence /safe/output/evidence
```

The verifier fails closed on changed artifact bytes, evidence checksums,
source repository, commit, and build metadata, dependency locks, SBOM hashes,
or provenance subjects. In GitHub Actions `--source-uri` defaults to the
repository running the workflow.

## In-app signatures

The Cosign signatures above are the public record of a release, and anyone
can check them. A site cannot: PHP on a shared host has no way to verify a
Sigstore bundle. So KomaEngine also signs two small documents with one
long-lived Ed25519 key, and a site checks those itself with PHP's sodium
extension before it uses them:

- `https://komaengine.com/releases/update.json` (schema `koma-update-v1`),
  for one-click core updates, at most 64 KB;
- `https://komaengine.com/directory/index.json` (schema
  `koma-directory-v1`), for the plugin and theme directory, at most 1 MB.

Each document has a detached signature beside it, `update.json.sig` and
`index.json.sig`, of at most 1 KB:

```json
{"key_id": "0123456789abcdef", "signature": "<base64 Ed25519 signature>"}
```

The signature covers the document's exact bytes. The key id is the first 16
hex characters of the SHA-256 of the raw 32-byte public key. The document
itself is a JSON object that carries:

- `schema`: the schema name above;
- `serial`: a positive integer that rises with every publication;
- `generated_at` and `expires_at`: UTC times written as
  `2026-11-20T00:00:00Z`, at most 45 days apart.

A site refuses a document signed by a key it does not trust, one that does
not match its signature, one of the wrong schema, an expired one, one issued
more than five minutes ahead of the site's clock, one with a lower serial
than the highest the site has accepted for that schema, and anything over
its size cap. A site records a serial only after it has used the document
successfully, so a document that fails later cannot lock out the real one.
Without the sodium extension nothing verifies, and Health and
`php artisan koma:doctor --mode=operational` say so as a warning.

**Trusted keys.** The public keys are pinned in `config/koma.php` under
`koma.trust.keys`, key id to base64 public key, so a key reaches a site only
inside a release. The production key, made November 23, 2026, has key id
`c00c935ce583eb48` and public key
`HJhm9z4vbO2wEWA9R2gClK+wS/jkv974SlPRz/5SLLg=`. `KOMA_TRUST_TEST_KEYS` (comma-separated `id:base64`
pairs) adds keys for tests and rehearsals; it is ignored when `APP_ENV` is
`production`, and while it is honored Health's Release box says **Test
signing keys are trusted**.

To rehearse a one-click update on a real test host, `KOMA_TEST_UPDATE_FEED`
(an `https://` address) stands in for `https://komaengine.com/` for the
update feed (`releases/latest.json`), the signed manifest
(`releases/update.json`), and the release ZIP, which must be under its
`downloads/`. It is also ignored when `APP_ENV` is `production`, and while it
is honored Updates and Health say **Updates come from a test feed**.
`tests/Release/self-update-rehearsal-kit.sh --feed-url URL --output DIR`
builds a candidate, a successor that updates and one that rolls back, signs
both feeds with a key made for the kit, and writes the steps;
`write-update-manifest.sh --downloads-url` points a manifest at such a feed.
The directory is not affected.

**The private key** never enters GitHub, CI, or a server. It stays offline on
the maintainer's machine in a mode-0600 file, with an offline copy, and
every signature is made with `scripts/release/koma-sign.sh`, which runs in
the pinned PHP image with no network and mounts only the key file and the
document's folder:

```bash
scripts/release/koma-sign.sh keygen /path/outside/the/repository/koma-signing.key
scripts/release/koma-sign.sh sign /path/to/koma-signing.key update.json
scripts/release/koma-sign.sh verify PUBLIC_KEY_BASE64 update.json
```

`keygen` refuses to overwrite a file and prints only the key id and the
public key. `sign` writes `<file>.sig` and refuses a key file that other
users can read. `verify` checks `<file>.sig` against a public key.

**Rotation.** A signature file holds one signature, so a new key replaces
the old one in steps: pin the new public key beside the old one in a
release; keep signing with the old key until the releases that trust only
the old key are no longer supported; then sign with the new key; and remove
the old key in a later release. A site on a release that predates a key
cannot verify documents signed by it, so it keeps updating by hand until it
reaches a release that pins the new key.

## Publishing an update or a directory package

Every step below runs on the maintainer's machine. The scripts run their PHP
in the pinned PHP image with no network, and none of them signs: signing is
always a separate command the maintainer runs with the offline key, and the
signed pair is then committed to `website/data/signed/` and deployed with the
website. Packages are uploaded to `https://komaengine.com/downloads/` with
`website/deploy/site.sh upload`, which refuses to replace a file of the same
name with other bytes.

**A directory package.** Extensions offered only through the directory live
in `extensions/plugins/<slug>/` or `extensions/themes/<slug>/`, outside the
release ZIP and image. Build the package from the exact commit:

```bash
scripts/release/package-extension.sh --source-ref FULL_COMMIT \
  --path extensions/plugins/premium-chapters --output /safe/output/packages
```

The same command with `--path extensions/plugins/koma-ads` builds Koma Ads. It checks the
manifest (the slug matches the folder, `version` is `x.y.z`,
`requires.koma` is present, and a plugin's `entry` exists) and the contents:
no `.env` file, no
string shaped like a live Stripe key or webhook secret anywhere or like a test
key outside a vendored package's documentation, and a bundled Composer
`vendor/` that matches `composer.lock` exactly with no development packages.
It leaves out a top-level `tests/` folder, which stays in the repository for
Community's test suite. It then writes `premium-chapters-<version>.zip` with one root folder, so the
same commit always gives the same bytes. A published file is never replaced,
so a changed package always needs a new version. List the package in `website/data/directory.json`
(`type`, `slug`, `version`, `homepage`, and for a theme an optional `preview`
image beside the packages), then write the index with the next serial:

```bash
scripts/release/write-directory-index.sh --source website/data/directory.json \
  --packages /safe/output/packages --serial NEXT_SERIAL --output /safe/output/index.json
```

**A core update.** After a release is published, write the manifest for its
release ZIP (the same bytes as the GitHub release asset):

```bash
scripts/release/write-update-manifest.sh --zip /path/to/komaengine-YYYYMMDD-HHMMSS.zip \
  --version X.Y.Z --min-from X.Y.Z \
  --release-url https://github.com/komaengine/komaengine/releases/tag/vX.Y.Z \
  --serial NEXT_SERIAL --output /safe/output/update.json
```

`--min-from` is the oldest installed version that may update to this one in
one step. The script refuses a ZIP whose `VERSION` or build metadata is for
another version, and takes the minimum PHP version from its `composer.json`.

**Sign, check, and publish.** Each serial must be higher than the last one
published for that document; sites refuse a lower one. Both documents expire
30 days after they are written, so the index is re-signed at least monthly
even when nothing changed.

```bash
KOMA_SIGNING_KEY=/absolute/path/to/koma-signing.key
scripts/release/koma-sign.sh sign "$KOMA_SIGNING_KEY" /safe/output/index.json
scripts/release/koma-sign.sh verify PINNED_PUBLIC_KEY /safe/output/index.json
cp /safe/output/index.json /safe/output/index.json.sig website/data/signed/directory/
website/deploy/site.sh upload /safe/output/packages/premium-chapters-1.0.0.zip
website/check.sh
website/deploy/site.sh deploy
```

The update manifest goes to `website/data/signed/releases/` the same way, and
its ZIP is uploaded with `site.sh upload` before the deploy. Upload packages
before deploying the documents that name them, so no site sees a document
whose download is missing.

Give the key file as an absolute path. A relative one such as
`../koma-signing.key` resolves against the current folder, which is not the
repository root when you work from a Git worktree.

**Serials.** Both documents use the signing date and a two-digit count for
that day, `YYYYMMDDNN`: the first document signed on December 9, 2026 is
`2026120901`, a second that day `2026120902`. That keeps every serial above
the last one published for the document, whichever key signed it, and makes
each one say when it was made.

**Re-signing every four weeks.** A document 30 days old is expired and every
site refuses it: Updates then shows no verified release, and Add new cannot
list the directory, until a fresh document is deployed. So both documents
are re-signed every four weeks, even when nothing changed, with the next
serial. For the update manifest, write it again for the same release ZIP and
keep its original release date, which otherwise defaults to the signing
date:

```bash
scripts/release/write-update-manifest.sh --zip /path/to/komaengine-YYYYMMDD-HHMMSS.zip \
  --version X.Y.Z --min-from X.Y.Z \
  --release-url https://github.com/komaengine/komaengine/releases/tag/vX.Y.Z \
  --released YYYY-MM-DD --serial NEXT_SERIAL --output /safe/output/update.json
scripts/release/write-directory-index.sh --source website/data/directory.json \
  --packages /safe/output/packages --serial NEXT_SERIAL --output /safe/output/index.json
```

Then sign, verify, and copy both pairs into `website/data/signed/` as above,
commit them, run `website/check.sh`, deploy, and run
`website/check-live.sh --grep signed`, which checks each document's
signature with the pinned key, its expiry, and every download it names. The
same check warns once a document has less than a week left.

**A bad document.** Never fix a published document by going back: a site
that accepted serial N refuses anything lower, so rolling the website back to
an older signed pair, or signing an older document again with its old serial,
reaches no site that already saw N. Write the corrected document, sign it
with the next serial, and deploy it. A package file on komaengine.com can
never take other bytes under its name, so a fixed package is published as a
new version, with a new directory entry and index.

`tests/Release/release-tooling-smoke.sh` runs all of this against a throwaway
repository and key, and packages Premium Chapters and Koma Ads from this one: the
packages, the index, and the manifest twice each with identical bytes, the refusals, signing, and verification with the
application's own checker.

## Retention

Release assets are never deleted or replaced. Superseding evidence requires a
new release. Image signatures and BuildKit attestations stay attached to the
immutable image digests in the registry.
