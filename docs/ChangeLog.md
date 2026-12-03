[Home](../README.md) > Change log

# Changelog

## Upcoming
- **Change**: Move to immutable dates for DBAL 4.6, upgrading sessions from the previous release
- **Change**: Security: static files (`/build`) are served with `Strict-Transport-Security` and `X-Content-Type-Options: nosniff`, like the pages (App Engine `http_headers`; check on dev or test with `curl -sI` of a `/build` file)
- **Change**: Security: the Content-Security-Policy restricts form submissions to the site (`form-action 'self'`) and is no longer also sent as the obsolete `X-Content-Security-Policy`. Check on dev or test that logins and survey forms still submit
- **Fix**: Security: passcode login is throttled: after 5 attempts in a minute for one first code (from one IP), the login page asks the user to wait; each refusal is logged as a warning with the IP
- **Fix**: Security: `/cron/*` routes no longer accept an `X-Cloudscheduler: true` header, which anyone could send (App Engine only strips `X-Appengine-*` headers), so only App Engine cron (`X-Appengine-Cron`) can trigger them. **Must be verified on the GCP dev or test environment before release**: the scheduled jobs still run (App Engine's Cron jobs page, or 200s for `/cron/` from `0.1.0.2`/`0.1.0.1` in the request log), an outside `curl` of `/cron/messenger/consume` with `-H 'X-Cloudscheduler: true'` or `-H 'X-Appengine-Cron: true'` gets a 404, and no Cloud Scheduler job targets `/cron/*`
- **Change**: Tests: `bin/dast` runs a ZAP scan against a disposable, seeded stack (see [DAST](Dast.md))
- **Change**: CI: GitHub Actions runs the test suites, static checks, dependency audits and (on demand) screenshots, and `bin/screenshots` takes screenshots in a disposable stack (see [CI](CI.md))
- **Change**: Tests: a MySQL test suite (`bin/test-mysql`) runs the migrations, views and MySQL-only SQL on a disposable MySQL 8.0.18 configured like production, and the SQLite suite now enforces foreign keys (see [MySQL tests](MySqlTests.md))
- **Feature**: `app:notifications:check-legacy-messages`: read-only pre-deploy check that no queued Notify message still names a survey as its origin, with best- and worst-case times by which they will have cleared (see [notifications deployment](features/2026-09-notifications-revamp.md#deployment))
- **Feature**: CSRGT: email and SMS reminders for surveys still in progress after their survey period (SMS capped per financial year)
- **Feature**: Short login link (`/c/<token>`, `((loginLink))` in Notify templates) that opens the login page with code 1 prefilled
- **Fix**: Deleting an in-progress CSRGT survey whose response has no vehicle yet (survey cleanup cron / admin deletion) no longer crashes
- **Fix**: Admin: choosing "Empty" for goods carried on a day stage/summary once again hides the hazardous goods, cargo type, weight and number-of-stops fields
- **Fix**: A request that doesn't match a route no longer opens a database connection or starts the session, and during maintenance an unknown URL now shows the 404 page (see [ADR](ADRs/2026-10-12-404s-without-database.md))
- **Change**: Tests: tests that call the real GOV.UK Notify API are in the `notify-api` group, excluded by default (`vendor/bin/phpunit --group notify-api` to run them)
- **Change**: Tests: functional tests run in-process on BrowserKit; only `JavaScriptBehaviourTest` uses a real browser (see [ADR](ADRs/2026-10-08-browserkit-first-functional-tests.md))

## 2026-10-14
- **Feature**: Outward code checker
- **Change**: Remove same-origin-destination-stop flag
- **Change**: IRHS: Business details summary - remove "Next steps" and change "Add vehicles" -> "Continue"
- **Change**: Notifications: replace the four sent-date columns with append-only notification rows
- **Change**: 404 pages no longer hit the database
- **Fix**: CSRGT quality flags getting out of sync
- **Fix**: Edge case bug in SurveyResponse->hasJourneys()
- **Fix**: CSRGT quality flags not updated when a vehicle is marked exempt, sold, scrapped or on hire (and its days deleted)

## 2026-08-10
- **Update**: Update exempt vehicle question to be more inclusive / less prescription (our list of exempt vehicles wasn't exhaustive, which confused some owners of exempt vehicles)
- **Fix**: LCNI: `rfs:dev:lcni-fix-jammed-names` repair command (jam splitting, DVLA-duplicate merging, comma/double-space cleanup; resumable, dry-run, per-flag opt-in)
- **Fix**: Migrate notify data_class to their new bundle equivalents so that invites are correctly shown

## 2026-07-02
- **Update**: IRHS: Port the CSRGT vehicle-weights input normalisation (remove of "kg" etc) to the IRHS vehicle/trip weight forms and clarify the carrying-capacity help text
- **Fix**: Fix broken state change button translation strings
- **Fix**: Fix admin final-details screen regression

## 2026-06-30
- **Feature**: CSRGT quality flags
- **Update**: Add ActivityStatusOther to IRHS export views
- **Update**: Add AskedNewLgvQuestions flag to IRHS export views
- **Update**: Tune up CSRGT vehicle weight validations
- **Update**: Remove "kg" units, and comma/dot thousand separators from CSRGT vehicle weights inputs, and convert explicit tonnes (e.g. "3.8 T") to kilograms (common user errors)
- **Update**: IRHS: User can continue survey when estimated annual HGV count is zero. Updated copy to clarify when the period the annual count is referring to (i.e. the year after the survey period)   

## 2026-04-30
- **Update**: Move DB views and SQL functions out of Doctrine migrations into a dedicated `sql/` directory, applied by `bin/console app:views:apply`. See [Database views and functions](Views.md).
- **Fix**: `view_international_firms` / `view_export_international_survey` regression — the Feb 2026 SubmissionDate migration wholesale-replaced these views with a pre-HGV/LGV-split body. Corrected bodies now live in `sql/views/`.
- **Fix**: Fresh-DB migrations restored — patched DBAL 2->4 and Symfony Uid API mismatches in some migrations.
- **Fix**: Domestic stop reorder bug
- **Fix**: view_export_domestic_driver_availability - correctly output averageWageIncrease and averageBonus as decimal columns

## 2026-03-11
- **Feature**: Postcode changeover feature ("Postcode or place name" -> "Postcode" [or first part, thereof])
- **Feature**: Global Email Blacklist - prevent emails being sent to specified addresses with admin UI for management and visual indicators in survey views
- **Feature**: LCNI information shown in CSRGT/IRHS invitation/reminders tab, send manual reminder page, and add survey page
- **Update**: Add SubmissionDate to CSRGT and IRHS export views
- **Update**: Add WeekNumber to CSRGT export views
- **Update**: Add businessName, state, weekNumber and isNorthernIreland to DriverAvailability export views
- **Update**: Add "We only used LGVs" answer to international reason-for-empty-survey

## 2025-12-04
- **Feature**: Federated queries export views
- **Feature**: IRHS: Flag returns + vehicles with empty loading actions
- **Fix**: Routes list in admin had lost view links, and couldn't be edited or deactivated
- **Fix**: Missing spacing between buttons on IRHS frontend
- **Update**: Improve LCNI import process
- **Fix**: Trim whitespace from LCNI company names (existing DB records and entity setter)
- **Fix**: Reduce repeated whitespace when looking up business name in LCNI

## 2025-08-19

- **Fix**: include rebrand assets in webpack file copy list
- **Update**: allow CSV for LCNI import to improve speed/memory usages
- Tidy up dev requirements in composer.json
- **Fix**: remove hyphen from `place-name`. Corrected to `place name`
- **Fix**: RoRo remember me
- **Update**: make symfony lock (used for rate limiting) use the existing doctrine connection instead of creating its own
- **Fix**: Roro login error display was missing the title param
- **Update**: Remove QA column from CSRGT survey list
- **Update**: Add Empty day detection to CSRGT

## 2025-07-07

- **Update**: Bring ghost bundle up to date
- **Update**: Gov.uk rebrand
- **Update**: Bring external screenshot generation code in to this repo
- **Update**: move CSRGT contact business name question - it was a potential block for horsebox owners 

## 24th June 2025

- **Update**: Re-factor/combine LCNI
- **Update**: Admin - Sort bulk import results by LCNI tag
- **Fix**: Double import check issue on CSRGT
- **Fix**: Themed root forms were missing `form_errors` call
- **Update**: Change fields compared for uniqueness check on IRHS/Add survey

## 2nd April 2025

- **Update**: sort and tag DVLA/DVSA import review pages, so that those with LCNI records appear at the top
- **Update**: add firm reference no to IRHS import review page
- **Update**: replace two separate LCNIs with single unified one, also allowing DVSA email list to be imported

## 12th December 2024

- **Fix**: Symfony CVE 2024-50340. Disable register_argv_argc directive
- **Update**: Prevent double import (DVSA/DVLA)
- **Update**: Prevent import (DVSA/DVLA) too far in advance
- **Update**: IRHS - when a survey straddles more than one period, include the firm in all relevant exports
- **Fix**: couldn't re-issue domestic surveys due to earlier update preventing double imports

## 12th November 2024

* **Fix:** IRHS "send reminder unavailable" page was broken
* **Update**: IRHS - remove trip distance (using cut off date 2024-09-17)
* **Update**: CSRGT - change fuel question in final details wizard to include fuel type

## 22nd July 2024

* **Feature:** Further increase measure to further prevent two different wizards from running at once

## 2nd July 2024

* **Feature:** Deletion of old data (2 years), and personal data (1 year)
* **Fix:** Admin - pre-enquiry list page has no default sort order
* **Fix:** Admin - fix error on Operator Groups list page
* **Fix:** Admin - show warning notification upon failed transition event (e.g. trying to close an already-closed survey)
* **Fix:** Admin - CSRGT summary days are showing distance where they should be showing weight
* **Fix:** Admin - CSRGT missing "capacity" data when truck is empty

## 21st May 2024

* **Feature:** Use extracted govuk-frontend-bundle and in the process upgrade to govuk-frontend 5.3.1
* **Feature:** Admin - IRHS/Pre/RoRo - add links on survey view screens to list page (searching by company) and other related pages
* **Fix:** Admin - CSRGT - enter-initial-details screen could be visited even after initial details added
* **Fix:** Cancel button on survey feedback screen triggers validation
* **Change:** Admin - Driver-availability export - change so that export is now by year/month
* **Change:** Update various copy to change "> 3.5t" to "HGV"  

## 17th April 2024

* **Feature:** IRHS - Loading without unloading checks
* **Feature:** CSRGT - Add GrossWeight to the export
* **Feature:** CSRGT Admin - add a flag for likely hire companies on the list screen and survey view screen  
* **Fix:** Fix bug on RoRo admin unassign route screen
* **Fix:** Fix "Session was used while the request was declared stateless" error in dev environment
* **Fix:** Fix bug on Domestic where crash could be caused by visiting summary wizard on a stop day or vice-versa

## 2nd April 2024

* **Change:** Upgrade to Symfony 6.4 and PHP 8.3
* **Change:** Utilise Rector and Phpstan to improve code quality and add further tests
* **Fix:** Fix problem with DecimalToStringTransformer that caused an error  

## 26th Mar 2024

* **Feature:** Add functional tests for IRHS wizards: initial details, add vehicle, add trip, add action
* **Feature:** When deleting/updating/adding LCNI, update emails on relevant surveys
* **Change:** Upgrade govuk-frontend to 3.15 and start using the Tudor Crown branding
* **Change:** Various minor changes to combat occasional user login-related confusions caused by copy/paste and letter/form differences

## 18th Jan 2024

* **Fix:** CSRGT Admin - List page filters: Allow next year to be chosen, and don't break if week 53 selected on a year that doesn't have that week. 
* **Change:** CSRGT - update "The vehicle was not taxed" answer to mention "SORN".
* **Change:** Roro Admin - Dev-mode auto-login is now a feature rather than having its own env flag.
* **Feature:** Admin - add a simple utility to lookup user identifiers and find their corresponding CSRGT/IRHS/PreEnquiry survey.
* **Change:** Pre-enquiry - remove approved state
* **Change:** RoRo - add SurveyState to export data
* **Feature:** CSRGT - when reissuing a survey, autofill recipient email from hiree/new owner
* **Feature:** IRHS - validate reference number when adding a survey manually, to make sure that it includes a week number
* **Feature:** CSRGT / IRHS - Early response question in closing details
* **Change:** CSRGT - minor change to help text of initial details > contact details > business name
* **Change:** CSRGT / IRHS / Pre-enquiry - make user/pass input fields tolerant of spaces and/or a prefixed # symbol

## 4th January 2024

* **Feature:** Add a checkbox to the CSRGT DVLA import screen allowing surveys to be created in the past 

## 19th December 2023

* **Feature:** RoRo - Operator Groups  
  - Operators groups can be created by the admin
  - Operators can then switch between Operators whose name starts with the Operator Group's name.
    - e.g. Given Operator group "Toast Ferries" and operators "Toast Ferries - Plymouth" and "Toast Ferries - Portsmouth",
           users of these operators would be able to switch between them (in order to administrate each other's surveys).
  - As a part of this update, the "route bookmarking" feature has been removed, as it was intended to perform a similar role.
* **Change:** RoRo - bulk data entry now accepts "unacc" as a key for unaccompanied trailer data
* **Change:** RoRo - show data entry method used in admin when viewing survey, and also in exports
* **Change:** Add admin dashboard entries for Pre-Enquiry / RoRo
* **Change:** RoRo - show operator/port numbers on RoRo admin list page, and allow searching by them
* **Change:** RoRo - Add OperatorGroup-related guidance text to the Operator view page
* **Fix:** RoRo - APP_DISABLE_REMINDERS environment var now correctly passed through to app
* **Fix:** RoRo - reminder should be sent on day 8 rather than day 9

## 1st November 2023

* **Fix:** Pre-enquiry - Fix export crash when unfilled survey closed by admin
* **Change:** Pre-enquiry - Disallow state change to CLOSED when survey not filled
* **Change:** RoRo + Pre-enquiry - export surveys in both CLOSED and APPROVED states
* **Change:** RoRo - remove the QA mechanism
* **Change:** RoRo - export now includes isApproved flag
* **Fix:** RoRo - route + operator codes now 2-digit zero-padded in exports
* **Fix:** RoRo - when survey filled, empty counts should be exported as zero rather than NULL

## 30th October 2023

* **Update:** Maintenance banners now additionally shown on each survey's dashboard.
* **Change:** RoRo - Export isActive and comments fields, making sure all count fields are NULL when isActive is false.
* **Fix:** RoRo - Turn autocomplete off for country vehicle count form as Safari wants to autocomplete these fields.
* **Fix:** RoRo - Fix duplicate email address error when adding a new operator user.
* **Fix:** RoRo - Fix missing operator code and port code validation.

## 24th October 2023 

* **Feature:** [RoRo survey](./RoRo.md)
* **Change:** Smartlook integration and removal of Wisdom.
* **Fix:** A bug was causing empty email addresses to be passed to Notify.
* **Fix:** NotifyApiResponse should have a nullable recipientHash.
* **Fix:** Notification sent date is now recorded when processing messages (rather than on successful completion) to 
avoid perpetual requeue of failed messages.
* **Fix**: Update dbrekelmans/bdi to fix broken Selenium driver updates for Chrome.
* **Fix**: Fix LCNI validation
* **Fix**: Fix broken date text searches in admin, and allow date searching on IRHS admin list page
* **Feature**: Roro screenshots
* **Change:** Change port edit voter (can only edit ports that aren't a part of a route)
* **Feature**: Implement log processors to add session_id and user_id to log entries
* **Feature**: Add ability to be able to selectively disable reminders for each survey type via the APP_DISABLE_REMINDERS environment variable

## 7th June 2023

* **Feature:** Feedback form
* **Fix:** A bug was causing a crash in pre-enquiry when the invitation address was not set.
* **Fix:** Auto generate any missing proxy files in production.

## 16th February 2023

* **Change:** Update IRHS Trip Start/End form copy to highlight that these should be UK locations.
* **Change:** CSRGT: Validation change - Day summary's number of stops must total at least five. 
* **Feature:** Add routines to purge inconsistent survey data (e.g. has journeys, but reason-for-empty-survey filled).
* **Feature:** Can now use markdown in labels + help (merged from NTS).
* **Fix:** A bug was causing empty email addresses to be passed to Notify.
* **Fix:** NotifyApiResponse should have a nullable recipientHash.
* **Fix:** A bug was a crash in ManualReminderHelper when approving and then re-opening an empty survey.
* **Fix:** Small bug in display of approvals report.
* **Fix:** Don't show .env.local during cloud build.
* **Fix:** "Enter business and vehicle details" button not showing in admin.

## 2nd February 2023

* **Feature:** Manual reminders
  * Manual email reminders can now be triggered via the admin for in-progress surveys.  
    See [Reminders.md](./Reminders.md) for full details.
* **Feature:** CSRGT - Exempt vehicles
  * The "in-possesion of vehicle?" question now has a sub-question if answered with "yes"
  * The sub-question asks whether the user's vehicle is a horsebox/jetter etc
  * If it is, then the survey can then be directly submitted from the following page (to REJECTED state)
* **Feature:** CSRGT - Not-in-possession surveys can now be directly closed by the user.
  * This allows the user to skip the Driver Availability questions, which are not relevant to them.
  * The survey ends up in the CLOSED state.
* **Fix:** CSRGT Admin - Export - MOA was being exported as NULL rather than "NS".  
* **Fix:** IRHS Admin - "Final details" tab disappears when survey rejected
* **Fix:** CSRGT Admin - Reports - Remove errant "pre-enquiry" option in survey type dropdowns
* **Fix:** CSRGT Admin - Remove errant title on day stop stage delete page.
* **Change:** Change to lorry size description so that it's more obvious survey is only for vehicles of 3.5 tonnes and over.
* **Refactor:** [SurveyTrait](../src/Entity/SurveyTrait.php) / [SurveyInterface](../src/Entity/SurveyInterface.php): Rename notifiedDate -> invitationSentDate (to clarify field purpose)
* **Feature:** New improved [project documentation](../README.md)