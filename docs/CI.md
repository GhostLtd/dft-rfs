[Home](../README.md) > CI

# CI

GitHub Actions runs the workflows in `.github/workflows/`. Every job runs a command you can also run locally, so a red
job can be reproduced without GitHub.

No job needs a secret. The `notify-api` test group stays excluded, and nothing talks to GCP.

## Tests (`ci.yml`)

Runs on every push and pull request, and can be started by hand from the Actions tab.

| Job | What it runs | Run it locally | Artifacts |
|---|---|---|---|
| `tests` | the default (SQLite) suite, after `yarn build`; Chrome for `JavaScriptBehaviourTest` comes with the runner | `yarn build && vendor/bin/phpunit` | `test-results` (JUnit); `panther-error-screenshots` on failure |
| `static` | `composer validate`, `lint:container`, `lint:yaml`, `lint:twig`, PHPStan, shell syntax of the `bin/` and `docker/` scripts | the same commands, with `APP_ENV=test` | (none) |
| `mysql-tests` | the MySQL suite on a disposable MySQL 8.0.18 (see [MySQL tests](MySqlTests.md)) | `bin/test-mysql` | `mysql-test-results` (JUnit) |

## Dependency audits (`audit.yml`)

Runs when `composer.lock`, `yarn.lock`, `screenshots/yarn.lock`, the audit workflow, its summary script or the yarn
exceptions file change,
every Monday morning (new advisories turn up without any change here), and by hand. It's a separate workflow so that a newly published advisory doesn't turn the
test results red.

| Job | What it runs | Run it locally | Fails on |
|---|---|---|---|
| `php-audit` | `composer audit` on `composer.lock` | `composer audit --locked --abandoned=report` | any advisory. Abandoned packages are listed but don't fail it. |
| `js-audit` | `yarn npm audit --all --recursive` for the asset build (`/`) and the screenshot tool (`screenshots/`) | `yarn npm audit --all --recursive` (in each directory) | a `high` or `critical` advisory that isn't accepted (below), or an audit that didn't run. `moderate` and lower are listed but don't fail it. |

The yarn audit includes devDependencies on purpose: almost everything in `package.json` is one, including libraries
that end up in the shipped bundles, so `--environment production` would hide them. Its advisories are listed in the
job summary (`.github/scripts/yarn-audit-summary.mjs`), each with its ID and whether it fails the job. Run without
`--recursive`, the audit checks only the packages named in `package.json`, and misses nearly everything.

### Accepting an advisory there's no fix for yet

Update the package if a fixed version exists (`yarn up -R <package>`, or `composer update <package>
--with-dependencies`). If none does yet, and the advisory doesn't affect how we use the package, accept it for a
limited time rather than leave the audit red:

- **Yarn:** add it to `.github/yarn-audit-exceptions.json` (shared by both audits), with the advisory ID from the
  job summary, why it's acceptable, and an expiry date:

  ```json
  [{"id": 1251785, "package": "tar", "reason": "No fixed node-gyp yet; build-time only, never extracts untrusted archives", "until": "2027-01-31"}]
  ```

  It's still listed, as accepted. Once `until` has passed, it fails the job again, so it gets looked at again rather
  than forgotten. An entry without a reason or a valid date fails the job, and one that no longer matches anything is
  noted in the log, to be removed.
- **Composer:** add it to `config.audit.ignore` in `composer.json`, keyed by advisory or CVE ID, with the reason as
  the value. Composer has no expiry date, so put the date to look again in the reason, and remove the entry once the
  fix is out.

## Screenshots (`screenshots.yml`)

Runs by hand (Actions tab, "Run workflow", choosing the branch, the survey type and `APP_FEATURES`), and when the
`screenshots` label is added to a pull request. Pushing more commits to a labelled PR doesn't re-run it: remove and
re-add the label, or run it by hand on the PR's branch. It runs `bin/screenshots` (see [Screenshots](Screenshots.md))
and uploads `screenshots/output/` as the artifact `screenshots-<run number>`, kept for 14 days. The upload happens even
when a survey type fails, so `error.png` is there to look at.

Adding any other label to a PR still logs a skipped Screenshots run: GitHub can't filter `labeled` events by label name
before starting a run.

## Keeping the workflows current

Actions are pinned to a full commit SHA, with the version in a comment, and Docker images to exact tags. Nothing
updates them automatically (there's deliberately no Dependabot), so bump them by hand now and then: the actions in
`.github/workflows/`, and the `FROM` and `COPY --from` images in `docker/test-php/` and `docker/screenshots/`. Keep PHP
on 8.3 (production's runtime) and Node on 22. Vulnerable Composer and Yarn packages are reported by the dependency
audits above.

To check a workflow change:

```bash
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:1.7.12 -color
```
