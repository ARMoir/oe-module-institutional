# OE-07 — Facility context and operational scope

Author: Alex Moir

Use the resolved active native OpenEMR facility as the single operational context. The public bootstrap validates explicitly supplied positive facility IDs, rejects conflicting GET and POST values, rejects unknown or inactive facilities, and uses only active accessible facilities for implicit fallback. Operational facility selection respects the native restrict_user_facility global and users_facility schedule assignments (primary facility or assigned facilities; no assignments means unrestricted as in the native calendar). It does not establish a separate patient master or replace native patient ACLs.

Legacy top-level screens are aligned with the shared resolver. Facility selection is persisted with OpenEMR's native SessionUtil writable-session helper, rather than direct writes to the read-and-close session array. Explicit episode references in requests are checked against the selected facility. Observation protocol entry points additionally validate patient and encounter association, and room assignment checks episode ownership and active target location before recording a move. The bed movement repository validates episode ownership under a transaction lock. Facility-specific outbound log and queue settings are independent.

Acceptance tests use two distinct native facilities and test session selection, invalid/inactive facilities, cross-facility episode and raw-log access, native registration, and per-facility routing. The second endpoint is intentionally not delivered to a receiver during this test.

Remaining: complete access-control review for all non-ED specialty screens, cross-facility aggregate reports, internal identifiers other than explicit episode_id, native patient ACL/sensitivity enforcement across workflows, and negative tests for restricted users. Do not consider facility selection alone a security boundary. The active facility policy applies to operational screens, not to the shared patient master. Existing cross-facility transfers must be validated against an explicit workflow and ownership policy.
