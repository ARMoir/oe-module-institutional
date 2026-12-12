# Supported OpenEMR releases

Author: Alex Moir

Effective December 12, 2026, OpenEMR **8.6.0 is the minimum supported release** for ongoing institutional module development and acceptance testing. Newer releases are candidates for support after validation; this policy does not imply that untested future releases are certified. OpenEMR 8.5 is no longer included in the automated release integration matrix.

## Rationale — OE-01

OpenEMR 8.5's native procedure catalog editor (interface/orders/types_edit.php) appends the parent identifier to its SQL parameter array even though the INSERT statement expects it first. This can place values in incorrect columns and prevent correct creation of groups, orders and discrete result definitions. OpenEMR 8.6 prepends the parent identifier and fixes the defect.

- [8.5 source](https://github.com/openemr/openemr/blob/v8_5_0/interface/orders/types_edit.php)
- [8.6 source](https://github.com/openemr/openemr/blob/v8_6_0/interface/orders/types_edit.php)
- [Previous release integration results](https://github.com/ARMoir/oe-module-institutional/actions/runs/48982522056): OpenEMR 8.6 passed the full suite; OpenEMR 8.5 passed ADT and ORU integration, then failed native laboratory catalog creation.

Do not patch OpenEMR core or add module-specific workarounds for this resolved upstream defect. Existing 8.5 installations should upgrade and validate their native catalog, clinical workflows and interface configuration. Older releases may run portions of the module but are no longer supported targets. This is a support/testing policy, not a runtime installation restriction.

## Automated testing

- Native OpenEMR release integration: 8.6.0, with all existing browser acceptance assertions retained (registration, encounter linkage, ADT, ORU, terminology import and laboratory catalog).
- Independent PHP unit and static checks: 8.2, 8.3, 8.4, 8.5.
- Independent MariaDB module registration tests: 10.11, 11.4, 12.3.

The independent PHP and MariaDB matrices exercise module code and database behavior; they do not assert that every combination is a supported OpenEMR deployment. Follow upstream OpenEMR's platform requirements for the installed release.
