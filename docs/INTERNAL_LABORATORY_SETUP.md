# Internal laboratory configuration (optional)

Author: Alex Moir

The institutional module uses the native OpenEMR procedure provider, catalog, order, report and result tables. It does not automatically create a lab, import a catalog, transmit orders or configure clinical reference intervals. A facility that does not offer laboratory services may leave the advisory onboarding warnings unresolved.

## Supported OpenEMR release

Use OpenEMR 8.6 or a newer validated release. OpenEMR 8.5 has an upstream procedure catalog INSERT parameter-order defect (OE-01) that prevents correct creation of new catalog definitions. The module does not patch OpenEMR core. See [supported releases](SUPPORTED_RELEASES.md).

## Setup

1. Add an organization of type **Lab Service** in OpenEMR's Address Book.
2. In **Procedures > Providers**, register that organization as an active procedure provider. For manual/internal use the native default Download protocol is sufficient; do not transmit electronic orders to an external endpoint. Configure actual transport only for a validated external interface.
3. In **Procedures > Configuration** (Order Catalog), create a Group, add a Procedure Order, choose Laboratory Test and the appropriate provider, and enter a unique local identifying code. Add a Discrete Result under the order for each reportable analyte. Use the site's approved LOINC mappings and units.
4. Re-run Institutional Onboarding. Checks are site-wide, not facility-specific. They count active providers linked to active Lab Service address book entries, active coded order definitions assigned to those providers, and the proportion of those orders with at least one active coded result definition. External or narrative-only orders may intentionally omit result definitions. A PASS is a structural check, not a clinical validation or proof of an LIS interface.
5. Open a synthetic patient encounter in a test installation, place the order using the native procedure order form, enter results manually and review them. Do not use demonstration data in a clinical installation.

## Optional demonstration catalog

The following illustrative starter definitions can be entered manually using the native catalog editor. They are not automatically installed, are not a complete production catalog, and should only be used with synthetic patients. Local laboratory staff must verify specimen, method, LOINC, units, reference intervals and result reporting before adopting any definitions clinically. Do not use demonstration reference ranges for patient care.

| Group | Local order code | Order | Example LOINC | Discrete result examples (LOINC; example unit) |
| --- | --- | --- | --- | --- |
| Chemistry | DEMO-LYTE | Electrolyte panel | 24326-1 | Sodium (2951-2; mmol/L), potassium (2823-3; mmol/L), chloride (2075-0; mmol/L), total CO2 (2028-9; mmol/L) |
| Hematology | DEMO-HGB | Hemoglobin | 718-7 | Hemoglobin (718-7; g/dL) |
| Coagulation | DEMO-INR | INR | 6301-6 | INR (6301-6; ratio) |
| Urinalysis | DEMO-UPH | Urine pH | 5803-2 | Urine pH by test strip (5803-2; pH) |

Use an explicitly named demonstration laboratory and distinct local codes; do not overwrite existing catalogs. Configure additional tests and panels only after local validation.

## Reference

- [OpenEMR Procedures Module Configuration for Manual Result Entry](https://www.open-emr.org/wiki/index.php/Procedures_Module_Configuration_for_Manual_Result_Entry)
- [OpenEMR Procedure configuration and order process](https://www.open-emr.org/wiki/index.php/Procedure_configuration_%26_order_process)

The release acceptance suite checks the missing/partial/configured states, native provider and catalog save handlers, and the native order picker. Patient-linked order placement, result entry, finalization and ORU delivery are separate workflow acceptance tests (OE-05).
