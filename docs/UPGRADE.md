# Institutional Module Upgrade Notes

This module relies on `table.sql` for **fresh installs** via OpenEMR Module Manager.

## Supported releases

OpenEMR 8.6 is the minimum supported release going forward. Upgrade older OpenEMR installations using the native upgrade process, with backups and validation, before deploying current institutional module changes. See [supported releases](SUPPORTED_RELEASES.md).

## Important
`CREATE TABLE IF NOT EXISTS ...` does **not** modify existing tables.  
If you installed an earlier build and your database tables pre-exist, you must upgrade them explicitly.

## Recommended upgrade approach (dev/testing)
For a clean dev environment, the simplest option is:

1. Uninstall the module in Module Manager
2. Drop the module tables (all `oei_*` tables) in the database
3. Reinstall the module so Module Manager re-applies `table.sql`

## Minimal manual upgrade: oei_location (Bed Board)
If you already have `oei_location` but it lacks the new columns (e.g. `code`), run:

```sql
ALTER TABLE oei_location
  ADD COLUMN code VARCHAR(20) NOT NULL DEFAULT '' AFTER facility_id,
  ADD COLUMN location_type VARCHAR(20) NOT NULL DEFAULT 'ROOM' AFTER name,
  ADD COLUMN unit_name VARCHAR(40) NULL AFTER location_type,
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER unit_name,
  ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER is_active,
  ADD COLUMN notes VARCHAR(255) NULL AFTER sort_order;

ALTER TABLE oei_location
  ADD UNIQUE KEY uniq_oei_loc_fac_code (facility_id, code);

CREATE INDEX idx_oei_loc_fac_active ON oei_location (facility_id, is_active, sort_order);
```

If your existing `oei_location` table is an older ADT-lite schema with different columns, **drop and recreate** is recommended for now.

## Why we do it this way
We keep schema authoritative in `table.sql` so installs are deterministic and match project expectations.

## Durable outbound HL7 queue (0.40.1)

For an existing MariaDB installation, back up the database and apply
`sql/upgrade-hl7-queue.sql` before deploying the updated module. It adds
queue fields without deleting or re-sending historic rows. Fresh installations
use `table.sql`. Do not drop tables containing clinical data.

The ADT, ORU and MDM workers are registered in OpenEMR's existing background services.
OpenEMR 8.6's authenticated main-shell poll runs all due services in isolated CLI subprocesses; standalone module tabs invoke the same native endpoint. No module-specific scheduler or daemon is required during normal logged-in use. The native `OPENEMR__NO_BACKGROUND_TASKS` switch is respected. If the site requires delivery when no user is logged in, use its existing OpenEMR-wide background-service execution mechanism (not a separate module scheduler). For troubleshooting only, an operator can run one named service under the web-server account:

```sh
php bin/console background:services run --site=default --name=oei_hl7_outbound --force
```

The worker remains CLI-only to avoid blocking clinical requests; the native browser poll spawns those CLI processes automatically on OpenEMR 8.6. Verify automatic delivery and the existing site-wide unattended runner if unattended operation is required.
One native lease serializes worker invocations. The oldest pending message
per facility is sent first; transport failures retry after 60 seconds, up to
five total attempts. NACKs and exhausted retries remain terminal and visible
in the log; later messages may then proceed. Disabled facilities pause their
queue. Changing the destination pauses existing queued records instead of
silently rerouting them. ACK policy and timeout settings are read at delivery.
Retries preserve the exact HL7 message (including MSH-10). Delivery is
at-least-once, not exactly-once; a receiver must deduplicate if its ACK is lost.
Existing log rows have no known attempt count and are not replayed.
Clinical commits and queue insertion are separate in the current hooks, so a
database failure between them can still lose an event; atomic outbox integration
and operator-controlled replay remain follow-up work.

### Retry controls and ED event wiring

Facility Settings now expose maximum attempts (default 5) and retry interval
(default 60 seconds). Manual Retry is available for new terminal failures only;
it preserves lifetime attempts and original payload, permits an additional
delivery attempt, and does not bypass disabled interfaces or destination checks.
Operators must review potential duplicate/out-of-order delivery before retrying.
Pending, sending and retry counts cover all queue ages. A01 is the module's
existing ED-to-observation notification convention, not a general inpatient
admission claim. A02 is emitted on ED location changes. Atomic outbox integration
across all clinical paths remains outstanding.

### Pending ADT notifications

New event types are opt-in per facility in HL7 Settings; existing five events
remain enabled by default. A14/A27 and A16/A25 follow changes to the saved
disposition plan (not departure); A15/A26 follow named transfer destinations
and explicit cancellation/decline or destination replacement. The receiving
facility name is transmitted in PV1-42. Agree on its identifier with the
receiver before enabling these events. Repeated saves of the same plan do not
generate a second pending notification. Completion is not cancellation.
Inpatient discharge planning also emits A16 where appropriate. There is no
new A06/A07 conversion, identity merge, bed status, or true discharge reversal
workflow in this change. The new unit tests exercise transitions and fields;
installed browser acceptance of the new pending workflows remains outstanding.

### OE-06 — HL7 settings form

The original transport toggle only changed CSS visibility. A nonempty invalid
HTTP URL could therefore prevent native browser validation from submitting the
form while MLLP was selected. The corrected form disables inactive transport
controls both in server-rendered markup and when switching transports, preserves
their stored settings, removes the undefined toggleHl7Fields handler, and uses
the resolved session user for audit attribution. An installed browser regression
checks POST, database persistence and reload for both transports. This is a
reproducible failure mechanism, not proof that the original demo incident had
that exact invalid value. Do not bypass validation with form.submit() or
novalidate.

### OE-11 — Quick Arrival patient identity

Quick Arrival now performs an exact public patient identifier (pubpid / MRN)
lookup without numeric conversion or fallback to internal PID. Staff must
verify the displayed name and DOB and confirm registration. A short-lived
session-bound confirmation is consumed on submission; identity and uniqueness
are checked again inside the native registration transaction. Duplicate or
unmatched MRNs are rejected. Search is submitted by POST rather than in the URL.
Episode Intake remains available for broader search; its legacy search
behavior is unchanged. No historical patient or encounter identifiers are
modified. Browser regression covers MRN/PID collision, leading zeros,
ambiguous MRN, stale confirmation and duplicate registration.
