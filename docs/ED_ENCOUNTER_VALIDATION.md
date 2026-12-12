# Native encounter linkage at ED registration

This change makes Quick Arrival and Episode Intake use the same ED creation path. It uses OpenEMR's EncounterService::insertEncounter, including its native newpatient form and save events, then records the returned encounter NUMBER (not form_encounter.id) in oei_episode.eid. It leaves chart session selection and existing episodes alone. The default active office_visit category is used with clinical class EMER; review category and provider defaults with the site before deployment. No billing facility or attending assignment is inferred. A registrar not authorized as a provider does not become the encounter provider.

The patient row is locked in a core database transaction. A second registration while an active ED/OBS episode exists for the same patient/facility is rejected, not silently linked or overwritten. This applies to both intake paths, not to unrelated admission workflows. A04 is attempted only after commit when a notifier is supplied; notifier wiring and reliable retry are separate changes. Existing ED-to-OBS changes retain eid. Historical unlinked episodes need explicit review, not automatic backfill.

## Acceptance tests (disposable synthetic installation)

Test with OpenEMR 8.6 or a newer validated release and installed module dependencies. See [supported releases](SUPPORTED_RELEASES.md). Use an authorized registration account and fictional patients. Do not run against production.

1. From Quick Arrival, create an ED episode for a patient without an active ED/OBS episode at the facility. Verify WAITING history and a new native encounter in that patient's chart.
2. Repeat from Episode Intake using another patient. Verify arrival mode and triage note survive; facility matches the active institutional context.
3. Verify both paths created exactly one native encounter and one newpatient form per episode. Compare via the read-only query below.
4. Repeat either registration (including concurrent requests). Confirm the second is rejected and no second encounter, episode or WAITING history is created.
5. Try a nonexistent patient, an inactive facility, an account without newpatient add/write privileges and a restricted patient squad. Verify rejection and absence of new rows.
6. In a disposable database, simulate a failing episode or status-history INSERT and verify that the native encounter and form are rolled back. Core save-event listeners may have external side effects; validate them separately. A failed outbound A04 must not undo committed registration.
7. Move the episode to Observation, enter a native order and clinical note, and discharge. Verify the same eid remains linked. A later independent ED visit after closure should create a new encounter. No native discharge-class synchronization is introduced here.

```sql
SELECT e.id AS episode_id, e.pid, e.eid, e.facility_id,
       fe.id AS native_row_id, fe.encounter, fe.class_code,
       fe.facility_id AS native_facility, f.id AS chart_form_id
FROM oei_episode e
LEFT JOIN form_encounter fe ON fe.pid = e.pid AND fe.encounter = e.eid
LEFT JOIN forms f ON f.pid = fe.pid AND f.encounter = fe.encounter
    AND f.form_id = fe.id AND f.formdir = 'newpatient' AND f.deleted = 0
WHERE e.type IN ('ED', 'OBS')
ORDER BY e.id DESC;
```

The above are acceptance criteria, not claims of completed live testing. Run PHP lint on changed PHP files before installation. No schema migration is intended; confirm existing module and native tables are transactional and the installed core API is compatible. Review any site-specific encounter event listeners, category defaults and concurrent non-module registration paths before a production rollout.


## Automated regression checks

The CI workflow runs Composer validation, dependency installation, platform checks, lint of all tracked PHP files and the isolated registration test on PHP 8.2, 8.3, 8.4 and 8.5. A separate MariaDB 10.11, 11.4 and 12.3 matrix exercises the real module episode/history schema using a disposable database and a minimal native encounter service fixture. It verifies SQL joins, transaction rollback on a forced status-history write failure, concurrent duplicate registration, ED-to-OBS linkage, and a subsequent visit after closure.

The database test uses PDO and core service doubles; it is not an installed OpenEMR integration test. Real OpenEMR service events, ACL/session integration, core database adapter semantics, native chart visibility and actual HL7 delivery require the acceptance tests above. No clinical database or external credentials are needed by CI.

For a fork, enable GitHub Actions in the fork's Actions tab if workflows have not run. Pushes to main and fix/ or feature/ branches, pull requests targeting main, and manual dispatch are configured.

Run the isolated checks locally with `php tests/native_ed_registration.php`. On a new fork, enabling Actions does not necessarily replay earlier pushes; a subsequent push to the review branch should start the matrix. Review the CI run and each job conclusion before merging.
