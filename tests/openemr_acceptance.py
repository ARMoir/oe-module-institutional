"""Browser acceptance tests against a disposable, installed OpenEMR release."""
import os
import re
import uuid
import subprocess
from pathlib import Path
from urllib.parse import urlencode
from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[1]
BASE = "https://localhost:8443"
MODULE = BASE + "/interface/modules/custom_modules/oe-module-institutional/public"
COMPOSE = ["docker", "compose", "-p", "institutional-acceptance", "-f",
           str(ROOT / "tests/openemr-compose.yml")]


def sql(statement):
    return subprocess.check_output(
        COMPOSE + ["exec", "-T", "mysql", "sh", "-ec",
                   'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot --batch --skip-column-names openemr'],
        input=statement, text=True,
    ).strip()


def check(condition, description):
    if not condition:
        raise AssertionError(description)
    print("PASS:", description, flush=True)


def counts(pid):
    pid = int(pid)
    return tuple(map(int, sql(f"""
        SELECT (SELECT COUNT(*) FROM form_encounter WHERE pid={pid}),
               (SELECT COUNT(*) FROM forms WHERE pid={pid} AND formdir='newpatient' AND deleted=0),
               (SELECT COUNT(*) FROM oei_episode WHERE pid={pid}),
               (SELECT COUNT(*) FROM oei_episode_status_history h JOIN oei_episode e ON e.id=h.episode_id WHERE e.pid={pid} AND h.status_code='WAITING');
    """).split("\t")))


def linked(pid, facility):
    return sql(f"""
        SELECT e.id, e.eid, fe.encounter, fe.facility_id, fe.class_code
        FROM oei_episode e
        JOIN form_encounter fe ON fe.pid=e.pid AND fe.encounter=e.eid
        JOIN forms f ON f.pid=e.pid AND f.encounter=e.eid AND f.form_id=fe.id
            AND f.formdir='newpatient' AND f.deleted=0
        WHERE e.pid={int(pid)} AND e.facility_id={int(facility)} AND e.status='ACTIVE'
    """).split("\t")


def verify_icd10_import(page, facility):
    """Exercise the native ZIP importer and diagnosis finder on a disposable release."""
    if os.environ.get("INSTITUTIONAL_ACCEPTANCE") != "1" or os.environ.get("GITHUB_ACTIONS") != "true":
        raise RuntimeError("Run only in the disposable GitHub Actions environment")

    check(sql("SELECT COUNT(*) FROM icd10_dx_order_code WHERE active=1 AND valid_for_coding='1';") == "0",
          "Fresh release has no active codable ICD-10-CM terminology")
    onboarding = MODULE + f"/onboarding.php?facility_id={facility}"

    def readiness(status):
        response = page.goto(onboarding, wait_until="domcontentloaded")
        check(response is not None and response.ok, "Onboarding returns HTTP success")
        row = page.locator(".check-row").filter(has_text="ICD-10-CM diagnosis terminology")
        expect(row).to_have_count(1)
        expect(row.locator(".badge")).to_contain_text(status)
        return row

    row = readiness("WARN")
    expect(row).to_contain_text("No active ICD-10-CM diagnosis codes")
    expect(row.get_by_role("link", name="OpenEMR terminology import documentation")).to_have_attribute(
        "href", "https://www.open-emr.org/wiki/index.php/Import_Standard_Tables#Import/Upgrade_and_activate_ICD10"
    )

    # Use the archives shipped with this release exactly as installed.
    staged_dir = "/var/www/localhost/htdocs/openemr/contrib/icd10"
    staged = subprocess.check_output(
        COMPOSE + ["exec", "-T", "openemr", "find", staged_dir, "-maxdepth", "1", "-name", "*.zip"],
        text=True,
    ).strip()
    check(bool(staged), "OpenEMR ships staged ICD-10 archives")
    print("INFO: Bundled archives: " + ", ".join(staged.splitlines()), flush=True)

    # Ask the native staging endpoint to recognize the shipped filenames and
    # checksums. Use exactly the installation parameters supplied by its UI,
    # without modifying the archive contents or supported-release catalog.
    endpoint = BASE + "/interface/code_systems/"
    response = page.goto(endpoint + "list_staged.php?db=ICD10", wait_until="domcontentloaded")
    check(response is not None and response.ok, "Native ICD-10 staging endpoint returns HTTP success")
    install = page.locator("#ICD10_install_button")
    check(install.count() == 1, "Native staging recognizes bundled ICD-10 release: " + page.locator("body").inner_text()[:2000])
    expect(install).to_have_value("INSTALL")
    metadata = {key: install.get_attribute(key)
                for key in ("file_checksum", "file_revision_date", "version", "rf")}
    check(bool(metadata["file_checksum"] and metadata["file_revision_date"]),
          "Native staging supplies release checksum and revision date")
    params = urlencode({"db": "ICD10", "newInstall": "1",
                        **{key: value or "" for key, value in metadata.items()}})
    response = page.goto(endpoint + "standard_tables_manage.php?" + params,
                         wait_until="domcontentloaded", timeout=600000)
    check(response is not None and response.ok, "Native ICD-10 import returns HTTP success")
    expect(page.locator("body")).to_contain_text("Successfully installed the following database")
    codable = int(sql("SELECT COUNT(*) FROM icd10_dx_order_code WHERE active=1 AND valid_for_coding='1';"))
    check(codable > 50000, f"Native importer loaded {codable} active codable ICD-10-CM diagnoses")
    check(sql("SELECT COUNT(*) FROM icd10_dx_order_code WHERE dx_code='E119' "
              "AND formatted_dx_code='E11.9' AND active=1 AND valid_for_coding='1';") == "1",
          "Native importer formats and activates E11.9")
    check(int(sql("SELECT COUNT(*) FROM standardized_tables_track WHERE name='ICD10';")) == 1,
          "Native importer records the installed revision")
    print("INFO: Installed ICD-10 revision: " +
          sql("SELECT CONCAT_WS(' ',revision_version,revision_date) FROM standardized_tables_track WHERE name='ICD10';"),
          flush=True)
    readiness("PASS")
    code_desc = "Type 2 diabetes mellitus without complications"

    response = page.goto(BASE + "/interface/patient_file/encounter/find_code_dynamic.php?what=codes&codetype=ICD10",
                         wait_until="domcontentloaded")
    check(response is not None and response.ok, "Native diagnosis finder loads")
    search = page.locator("#my_data_table_filter input")
    expect(search).to_be_visible()
    search.fill("E11.9")
    result = page.locator("#my_data_table tbody tr").filter(has_text="E11.9")
    expect(result).to_have_count(1, timeout=30000)
    expect(result).to_contain_text(code_desc)
    print("PASS: Native ICD-10 code finder returns imported diagnosis E11.9", flush=True)


def verify_laboratory_catalog(page, facility):
    """Use native configuration forms and the real order picker on disposable OpenEMR."""
    if os.environ.get("INSTITUTIONAL_ACCEPTANCE") != "1" or os.environ.get("GITHUB_ACTIONS") != "true":
        raise RuntimeError("Run only in the disposable GitHub Actions environment")
    orders_url = BASE + "/interface/orders/"
    labels = ("Laboratory provider", "Laboratory order catalog", "Discrete laboratory results")

    def readiness(statuses):
        response = page.goto(MODULE + f"/onboarding.php?facility_id={facility}", wait_until="domcontentloaded")
        check(response is not None and response.ok, "Laboratory onboarding returns HTTP success")
        for label, status in zip(labels, statuses):
            row = page.locator(".check-row").filter(has=page.locator(".check-label", has_text=label))
            expect(row).to_have_count(1)
            expect(row.locator(".badge")).to_contain_text(status)
            if status == "WARN":
                expect(row.get_by_role("link", name="OpenEMR laboratory setup documentation")).to_be_visible()
        print("PASS: Laboratory readiness " + "/".join(statuses), flush=True)

    def submit_native_form(fields):
        # Submit real form fields and CSRF token through the authenticated
        # browser session; the native popup response closes its own window.
        form = page.locator('form[name="theform"]')
        expect(form).to_have_count(1)
        data = form.evaluate("(el) => Object.fromEntries(new FormData(el))")
        data.update(fields)
        data["form_save"] = "Save"
        response = page.request.post(form.evaluate("(el) => el.action"), form=data)
        check(response.ok, "Native configuration form POST succeeded")
        check("window.close" in response.text(), "Native configuration form completed save")

    readiness(("WARN", "WARN", "WARN"))
    # Only the synthetic address book organization is seeded. The provider
    # and all procedure definitions are created by the native form handlers.
    sql("INSERT INTO users (organization,abook_type,active,authorized) "
        "VALUES ('Institutional CI Lab','ord_lab',1,0);")
    org = int(sql("SELECT id FROM users WHERE organization='Institutional CI Lab';"))
    page.goto(orders_url + "procedure_provider_list.php", wait_until="domcontentloaded")
    scripts = "\n".join(page.locator("script").all_text_contents())
    match = re.search(r"""csrf_token_form\s*:\s*["']([^"']+)["']""", scripts)
    check(match is not None, "Native provider list supplies CSRF token")
    page.goto(orders_url + "procedure_provider_edit.php?" +
              urlencode({"ppid": "0", "csrf_token_form": match.group(1)}), wait_until="domcontentloaded")
    expect(page.locator('[name="form_name"] option[value="' + str(org) + '"]')).to_have_count(1)
    submit_native_form({"form_name": str(org), "form_protocol": "DL", "form_direction": "B",
                        "form_DorP": "D", "form_active": "on"})
    lab = int(sql(f"SELECT ppid FROM procedure_providers WHERE lab_director={org} AND active=1;"))
    check(lab > 0, "Native provider saved and linked to Lab Service address book organization")
    readiness(("PASS", "WARN", "WARN"))

    def create_type(parent, tier, name, code="", standard="", units=""):
        page.goto(orders_url + "types_edit.php?" + urlencode({"typeid": "0", "parent": str(parent)}),
                  wait_until="domcontentloaded")
        submit_native_form({"form_procedure_type": tier, "form_name": name, "form_lab_id": str(lab),
                            "form_procedure_type_name": "laboratory_test", "form_procedure_code": code,
                            "form_standard_code": standard, "form_units": units, "form_seq": "0"})
        return int(sql(f"SELECT procedure_type_id FROM procedure_type WHERE lab_id={lab} "
                       f"AND parent={parent} AND name='{name}' AND procedure_type='{tier}' AND activity=1;"))

    group = create_type(0, "grp", "CI Chemistry")
    panel = create_type(group, "ord", "CI Electrolyte Panel", "CI-LYTE", "24326-1")
    readiness(("PASS", "PASS", "WARN"))
    for name, code in (("Sodium", "2951-2"), ("Potassium", "2823-3"),
                       ("Chloride", "2075-0"), ("Total CO2", "2028-9")):
        create_type(panel, "res", name, code, code, "mmol/L")
    check(sql(f"SELECT COUNT(*) FROM procedure_type WHERE parent={panel} AND procedure_type='res' "
              "AND activity=1 AND procedure_code<>'';") == "4", "Native panel has four discrete results")
    readiness(("PASS", "PASS", "PASS"))
    page.goto(orders_url + "find_order_popup.php?" + urlencode({"labid": str(lab)}),
              wait_until="domcontentloaded")
    page.locator("#search_term").fill("CI-LYTE")
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.locator('[name="bn_search"]').click()
    expect(page.locator("table tbody tr").filter(has_text="CI Electrolyte Panel")).to_have_count(1)
    print("PASS: Native laboratory order picker finds configured panel", flush=True)

    # An order without its own active results must not be masked by another panel.
    empty_order = create_type(group, "ord", "CI Unconfigured Order", "CI-EMPTY")
    readiness(("PASS", "PASS", "WARN"))
    sql(f"UPDATE procedure_type SET activity=0 WHERE procedure_type_id={empty_order};")
    readiness(("PASS", "PASS", "PASS"))
    sql(f"UPDATE procedure_providers SET active=0 WHERE ppid={lab};")
    readiness(("WARN", "WARN", "WARN"))
    sql(f"UPDATE procedure_providers SET active=1 WHERE ppid={lab};")
    readiness(("PASS", "PASS", "PASS"))


def verify_oru_export(page, facility, pid, encounter, episode):
    """Synthetic native procedure rows; exercise actual settings and native worker."""
    table = "oei_hl7_oru_outbound_log"
    url = MODULE + f"/settings.php?facility_id={facility}#hl7-oru-settings"
    page.goto(url, wait_until="domcontentloaded")
    expect(page.locator('#oei-settings-form')).to_be_visible()
    expect(page.locator('[name="hl7_oru_enabled"]')).not_to_be_checked()
    expect(page.locator('[name="hl7_oru_preliminary"]')).not_to_be_checked()
    expect(page.locator('[name="hl7_oru_final"]')).to_be_checked()
    expect(page.locator('[name="hl7_oru_corrected"]')).to_be_checked()
    page.locator('[name="hl7_oru_mllp_host"]').fill("hl7-receiver")
    page.locator('[name="hl7_oru_mllp_port"]').fill("2575")
    page.locator('[name="hl7_oru_start_date"]').fill("2000-01-01")
    page.locator('[name="hl7_oru_enabled"]').check()
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.get_by_role("button", name="Save Settings").click()
    expect(page.locator('[name="hl7_oru_enabled"]')).to_be_checked()
    check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_enabled';") == "0",
          "ORU settings save independently while ADT is disabled")
    check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_oru_enabled';") == "1",
          "ORU enabled through native settings page POST")

    # These fixtures are deliberately synthetic. Native clinical UI ordering and
    # result entry are a separate acceptance test, not implied by this export test.
    sql(f"INSERT INTO procedure_order (patient_id,encounter_id,order_status,activity,procedure_order_type) "
        f"VALUES ({pid},{encounter},'complete',1,'laboratory_test');")
    order = int(sql(f"SELECT MAX(procedure_order_id) FROM procedure_order WHERE patient_id={pid};"))
    sql(f"INSERT INTO procedure_order_code (procedure_order_id,procedure_order_seq,procedure_code,procedure_name) "
        f"VALUES ({order},1,'CI-LYTE','CI Electrolyte Panel');")
    sql(f"INSERT INTO procedure_report (procedure_order_id,procedure_order_seq,date_collected,date_report,report_status) "
        f"VALUES ({order},1,NOW(),NOW(),'prelim');")
    report = int(sql(f"SELECT MAX(procedure_report_id) FROM procedure_report WHERE procedure_order_id={order};"))
    sql(f"INSERT INTO procedure_result (procedure_report_id,result_data_type,result_code,result_text,result,units,abnormal,result_status) "
        f"VALUES ({report},'N','NA','Sodium','140','mmol/L','no','prelim');")
    result_id = int(sql(f"SELECT MAX(procedure_result_id) FROM procedure_result WHERE procedure_report_id={report};"))
    sql(f"INSERT INTO procedure_specimen (procedure_order_id,procedure_order_seq,specimen_type_code,specimen_type,collected_date,volume_value,volume_unit) "
        f"VALUES ({order},1,'119364003','Serum specimen','2026-12-12 15:00:00',2.5,'mL'),"
        f"({order},2,'119361006','Other order line',NULL,NULL,'mL');")
    specimen = int(sql(f"SELECT procedure_specimen_id FROM procedure_specimen WHERE procedure_order_id={order} AND procedure_order_seq=1;"))
    sql(f"INSERT INTO procedure_specimen (procedure_order_id,procedure_order_seq,specimen_type_code,specimen_type,deleted) "
        f"VALUES ({order},1,'119361006','Deleted specimen',1);")

    def run():
        subprocess.run(COMPOSE + ["exec","-T","--user","apache","-w","/var/www/localhost/htdocs/openemr",
            "openemr","php","bin/console","background:services","run","--site=default",
            "--name=oei_hl7_oru_outbound","--force"], check=True)

    def count():
        return int(sql(f"SELECT COUNT(*) FROM {table} WHERE report_id={report};"))

    def verify_revision(revision, expected):
        row = sql(f"SELECT status,HEX(message_body),HEX(ack_body) FROM {table} "
                  f"WHERE report_id={report} AND revision={revision};").split("\t")
        check(len(row)==3 and row[0]=="SENT", f"ORU revision {revision} delivered")
        parts = {s.split("|")[0]:s.split("|") for s in bytes.fromhex(row[1]).decode().split("\r") if s}
        check(parts["MSH"][8]=="ORU^R01^ORU_R01" and parts["MSH"][10]=="T", "ORU message header and test mode")
        check(f"MSA|AA|{parts['MSH'][9]}\r" in bytes.fromhex(row[2]).decode(), "ORU ACK matches control ID")
        mrn = sql(f"SELECT pubpid FROM patient_data WHERE pid={pid};")
        check(parts["PID"][3]==f"{mrn}^^^CI-FAC^MR~{pid}^^^CI-FAC^PI", "ORU and ADT patient identity match")
        check(parts["PID"][18]==f"{episode}^^^CI-FAC^AN" and parts["PV1"][19]==f"{encounter}^^^CI-FAC^VN",
              "ORU and ADT account/visit identity match")
        check(parts["OBR"][3]==f"OE-RPT-{report}^CI-FAC" and parts["OBX"][4]==str(result_id),
              "Stable report and observation identifiers")
        check(parts["OBR"][25]==expected and parts["OBX"][11]==expected, "ORU lifecycle status preserved")
        spms=[line.split("|") for line in bytes.fromhex(row[1]).decode().split("\r") if line.startswith("SPM|")]
        check(len(spms)==1 and spms[0][2]==f"OE-SPM-{specimen}&CI-FAC",
              "ORU stable native specimen ID, excludes deleted and other order-line specimens")
        check(spms[0][4]=="119364003^Serum specimen^SCT" and spms[0][17]=="20261212150000",
              "ORU native specimen terminology and collection time")
        check(parts["OBX"][5]==("141" if expected=="C" else "140"), "ORU observation value preserved")

    run()
    check(count()==0, "Preliminary result skipped by default")
    page.goto(url, wait_until="domcontentloaded")
    page.locator('[name="hl7_oru_preliminary"]').check()
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.get_by_role("button", name="Save Settings").click()
    run()
    verify_revision(1,"P")
    run()
    check(count()==1, "Unchanged preliminary result not requeued")
    sql(f"UPDATE procedure_report SET report_status='final' WHERE procedure_report_id={report};"
        f"UPDATE procedure_result SET result_status='final' WHERE procedure_result_id={result_id};")
    run()
    verify_revision(2,"F")
    sql(f"UPDATE procedure_report SET report_status='correct' WHERE procedure_report_id={report};"
        f"UPDATE procedure_result SET result_status='correct',result='141' WHERE procedure_result_id={result_id};")
    run()
    verify_revision(3,"C")
    run()
    check(count()==3, "Unchanged correction not requeued")
    sql(f"UPDATE procedure_result SET result_status='cancel' WHERE procedure_result_id={result_id};")
    run()
    check(sql(f"SELECT status FROM {table} WHERE report_id={report} AND revision=4;")=="ERROR",
          "Canceled result requires reconciliation instead of invented deletion")
    page.goto(MODULE+f"/hl7_oru_log.php?facility_id={facility}", wait_until="domcontentloaded")
    expect(page.get_by_role("heading",name="HL7 ORU Outbound Log")).to_be_visible()
    print("PASS: separate ORU settings, preliminary/final/corrected lifecycle and persistent log",flush=True)


def verify_mdm_export(page, facility, pid, encounter, episode):
    """Synthetic clinical note rows; use real MDM settings and MLLP worker."""
    table = "oei_hl7_mdm_outbound_log"
    url = MODULE + f"/settings.php?facility_id={facility}#hl7-mdm-settings"
    page.goto(url, wait_until="domcontentloaded")
    expect(page.locator('#oei-settings-form')).to_be_visible()
    expect(page.locator('[name="hl7_mdm_enabled"]')).not_to_be_checked()
    expect(page.locator('[name="hl7_mdm_format"]')).to_have_value("TX")
    expect(page.locator('[name="hl7_mdm_availability"]')).to_have_value("AV")
    expect(page.locator('[name="hl7_mdm_note_types"]')).to_have_value("")
    page.locator('[name="hl7_mdm_mllp_host"]').fill("hl7-receiver")
    page.locator('[name="hl7_mdm_mllp_port"]').fill("2575")
    page.locator('[name="hl7_mdm_start_date"]').fill("2000-01-01")
    page.locator('[name="hl7_mdm_note_types"]').fill("progress_note")
    page.locator('[name="hl7_mdm_enabled"]').check()
    page.locator('[name="hl7_mdm_availability"]').select_option("UN")
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.get_by_role("button", name="Save Settings").click()
    check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_mdm_enabled';")=="1",
          "MDM enabled through native settings POST")
    check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_enabled';")=="0",
          "MDM settings do not enable ADT")
    # Clinical workflow is not simulated by these fixture inserts. Use a
    # real parent form link and native note type from the installed release.
    form_id=990001
    sql(f"UPDATE form_encounter SET sensitivity='' WHERE pid={pid} AND encounter={encounter};"
        f"INSERT INTO forms (date,encounter,form_name,form_id,pid,user,authorized,deleted,formdir) "
        f"VALUES (NOW(),{encounter},'Clinical Notes',{form_id},{pid},'admin',1,0,'clinical_notes');")
    def add_note(note_type, authorized, description):
        sql(f"INSERT INTO form_clinical_notes (form_id,date,pid,encounter,user,authorized,activity,clinical_notes_type,description) "
            f"VALUES ({form_id},CURDATE(),{pid},'{encounter}','admin',{authorized},1,'{note_type}','{description}');")
        return int(sql(f"SELECT MAX(id) FROM form_clinical_notes WHERE form_id={form_id};"))
    note=add_note("progress_note",1,"<p>Assessment</p><p>Stable ~ alert</p>")
    draft=add_note("progress_note",0,"Draft text")
    excluded=add_note("nurse_note",1,"Unapproved note type")

    def run():
        subprocess.run(COMPOSE + ["exec","-T","--user","apache","-w","/var/www/localhost/htdocs/openemr",
            "openemr","php","bin/console","background:services","run","--site=default",
            "--name=oei_hl7_mdm_outbound","--force"], check=True)
    def count():
        return int(sql(f"SELECT COUNT(*) FROM {table} WHERE note_id={note};"))
    def verify_revision(revision,event,content):
        row=sql(f"SELECT status,HEX(message_body),HEX(ack_body) FROM {table} "
                f"WHERE note_id={note} AND revision={revision};").split("\t")
        check(len(row)==3 and row[0]=="SENT",f"MDM revision {revision} delivered")
        parts={s.split("|")[0]:s.split("|") for s in bytes.fromhex(row[1]).decode().split("\r") if s}
        check(parts["MSH"][8]==f"MDM^{event}^MDM_T02" and parts["EVN"][1]==event,"MDM event structure")
        check(f"MSA|AA|{parts['MSH'][9]}\r" in bytes.fromhex(row[2]).decode(),"MDM ACK matches control ID")
        mrn=sql(f"SELECT pubpid FROM patient_data WHERE pid={pid};")
        check(parts["PID"][3]==f"{mrn}^^^CI-FAC^MR~{pid}^^^CI-FAC^PI","MDM and ADT patient identity match")
        check(parts["PID"][18]==f"{episode}^^^CI-FAC^AN" and parts["PV1"][19]==f"{encounter}^^^CI-FAC^VN",
              "MDM and ADT account/visit identity match")
        check(parts["TXA"][12]==f"OE-NOTE-{note}^CI-FAC" and parts["TXA"][17]=="DO" and parts["TXA"][19]=="UN",
              "Stable document number and truthful availability/authentication")
        check(parts["OBX"][2]=="TX" and parts["OBX"][3]=="11506-3^Progress Note^LN"
              and parts["OBX"][5]==content,"MDM LOINC, document name and repetition-delimited text")
    run()
    verify_revision(1,"T02",r"Assessment~~Stable \R\ alert")
    check(sql(f"SELECT COUNT(*) FROM {table} WHERE note_id IN ({draft},{excluded});")=="0","Draft and disallowed note types excluded")
    run()
    check(count()==1,"Unchanged document not requeued")
    sql(f"UPDATE form_clinical_notes SET description='<p>Assessment</p><p>Updated</p>' WHERE id={note};")
    run()
    verify_revision(2,"T08","Assessment~~Updated")
    run()
    check(count()==2,"Unchanged edit not requeued")
    sql(f"UPDATE form_clinical_notes SET activity=0 WHERE id={note};")
    run()
    check(sql(f"SELECT status FROM {table} WHERE note_id={note} AND revision=3;")=="ERROR",
          "Deactivated document flagged for reconciliation")
    page.goto(MODULE+f"/hl7_mdm_log.php?facility_id={facility}",wait_until="domcontentloaded")
    expect(page.get_by_role("heading",name="HL7 MDM Outbound Log")).to_be_visible()
    print("PASS: independent MDM settings, native note eligibility, T02/T08, ACK and persistent log",flush=True)


def author_native_supplemental_data(page, facility, pid, eid):
    """Use authenticated native 8.6 save paths for the supplemental ADT fixture."""
    summary = BASE + "/interface/patient_file/summary/"
    board = MODULE + f"/ed_board.php?facility_id={facility}"
    page.goto(board,wait_until="domcontentloaded")
    token=page.locator('input[name="csrf_token_form"]').first.get_attribute("value")
    check(bool(token),"Native chart switch has session CSRF token")
    response=page.request.get(summary+"demographics.php?"+urlencode({
        "set_pid":pid,"set_encounterid":eid,"csrf_token_form":token}))
    check(response.ok,"Native patient chart opened for fixture")

    # Real native medical-problem form, with an explicitly linked encounter.
    # I10 is already available through the imported ICD-10-CM code catalog.
    issue_url=summary+"add_edit_issue.php?"+urlencode({
        "thispid":pid,"thisenc":eid,"thistype":"medical_problem"})
    page.goto(issue_url,wait_until="domcontentloaded")
    form=page.locator('form[name="theform"]')
    expect(form).to_have_count(1)
    fields=form.evaluate("(el) => Object.fromEntries(new FormData(el))")
    fields.update({"form_title":"Synthetic native hypertension",
                   "form_diagnosis":"ICD10:I10","form_save":"Save",
                   "form_active":"1"})
    response=page.request.post(issue_url,form=fields)
    check(response.ok,"Native encounter-linked diagnosis form submitted")
    check(sql(f"SELECT COUNT(*) FROM issue_encounter ie JOIN lists l ON l.id=ie.list_id AND l.pid=ie.pid "
              f"WHERE ie.pid={pid} AND ie.encounter={eid} AND l.type='medical_problem' AND l.activity=1 "
              "AND l.diagnosis='ICD10:I10';")=="1","Native medical problem linked to the encounter")

    # The insurance editor's own authenticated internal API (same validation
    # and save service as the native GUI). The editor provides its API CSRF token.
    edit=page.request.get(summary+"insurance_edit.php")
    check(edit.ok,"Native insurance editor rendered")
    match=re.search(r"""let csrfToken\s*=\s*(['"])(.*?)\1\s*;""",edit.text())
    check(bool(match),"Native insurance editor supplies API CSRF token")
    puuid=str(uuid.UUID(hex=sql(f"SELECT HEX(uuid) FROM patient_data WHERE pid={pid};")))
    sex=sql("SELECT option_id FROM list_options WHERE list_id='sex' AND activity=1 AND LOWER(title)='female' LIMIT 1;")
    check(bool(sex),"Native female demographic option available")
    policy={"type":"primary","provider":"990001","plan_name":"CI Plan",
            "policy_number":"CI-POLICY","group_number":"CI-GROUP",
            "subscriber_fname":"Second","subscriber_lname":"Synthetic",
            "subscriber_relationship":"self","subscriber_DOB":"1992-01-01",
            "subscriber_street":"1 Synthetic Way","subscriber_city":"Test City",
            "subscriber_postal_code":"01001","subscriber_state":"MA",
            "subscriber_sex":sex,"accept_assignment":"TRUE",
            "date":"2000-01-01","date_end":"2098-12-31"}
    url=BASE+f"/apis/default/api/patient/{puuid}/insurance"
    headers={"apicsrftoken":match.group(2),"Content-Type":"application/json","Accept":"application/json"}
    response=page.request.post(url,headers=headers,data=policy)
    check(response.ok,f"Native insurance API accepted current policy (HTTP {response.status})")
    future=dict(policy,plan_name="Future Plan",policy_number="FUTURE-POLICY",date="2099-01-01",date_end=None)
    response=page.request.post(url,headers=headers,data=future)
    check(response.ok,f"Native insurance API accepted future policy (HTTP {response.status})")
    check(sql(f"SELECT COUNT(*) FROM insurance_data WHERE pid={pid} AND policy_number IN ('CI-POLICY','FUTURE-POLICY');")=="2",
          "Native coverage save created both policies")

    # Submit native demographics relation form. The existing synthetic intake
    # patient is the related person, so OpenEMR creates the person/link itself.
    field=sql("SELECT field_id FROM layout_options WHERE form_id='DEM' AND data_type=56 AND uor>0 ORDER BY seq LIMIT 1;")
    check(bool(field),"Native structured related-person demographics field enabled")
    page.goto(summary+"demographics_full.php",wait_until="domcontentloaded")
    form=page.locator("#DEM")
    expect(form).to_have_count(1)
    owner=sql(f"SELECT id FROM contact WHERE foreign_table_name='patient_data' AND foreign_id={pid} ORDER BY id LIMIT 1;")
    target=sql("SELECT id FROM patient_data WHERE pid=910002;")
    check(owner.isdigit() and target.isdigit(),"Native relation form has contact owner and synthetic target")
    relationship=sql("SELECT option_id FROM list_options WHERE list_id='related_person_relationship' AND activity=1 AND option_id='FND' LIMIT 1;")
    if not relationship:
        relationship=sql("SELECT option_id FROM list_options WHERE list_id='related_person_relationship' AND activity=1 ORDER BY seq LIMIT 1;")
    check(bool(relationship),"Native relationship list has an active code")
    fields=form.evaluate("(el) => Array.from(new FormData(el).entries()).filter(([k,v]) => typeof v === 'string')")
    prefix=f"form_{field}[0]"
    fields=[(k,v) for k,v in fields if not k.startswith(f"form_{field}[")]
    relation={"data_action":"ADD","owner_contact_id":owner,"target_table":"patient_data",
              "target_id":target,"relationship":relationship,"is_emergency_contact":"1",
              "contact_priority":"1","active":"1","first_name":"Intake","last_name":"Synthetic"}
    fields.extend((f"{prefix}[{key}]",value) for key,value in relation.items())
    response=page.request.post(summary+"demographics_save.php",
        headers={"Content-Type":"application/x-www-form-urlencoded"},data=urlencode(fields))
    check(response.ok,"Native structured emergency-contact form submitted")
    check(sql(f"SELECT COUNT(*) FROM contact c JOIN contact_relation cr ON cr.contact_id=c.id "
              f"JOIN person p ON p.id=cr.target_id WHERE c.foreign_table_name='patient_data' "
              f"AND c.foreign_id={pid} AND cr.target_table='person' AND cr.active=1 "
              "AND cr.is_emergency_contact=1 AND p.first_name='Intake' AND p.last_name='Synthetic';")=="1",
          "Native demographic save created active structured emergency contact")


def verify_facility_context(page, facility, first_episode):
    """Verify the selected facility, operational scoping and independent routing."""
    sql("INSERT INTO facility (name,facility_code,inactive) VALUES ('CI Second Institution','CI-SECOND',0),"
        "('CI Inactive Institution','CI-INACTIVE',1);")
    other=int(sql("SELECT id FROM facility WHERE facility_code='CI-SECOND';"))
    inactive=int(sql("SELECT id FROM facility WHERE facility_code='CI-INACTIVE';"))
    sql(f"INSERT INTO oei_location (facility_id,code,name,location_type,unit_name) "
        f"VALUES ({other},'CI-SECOND-ROOM','CI Second Room','ROOM','CI Second ED');"
        f"INSERT INTO oei_settings (facility_id,setting_key,setting_value,updated_datetime) VALUES "
        f"({other},'institutional_enabled','1',NOW()),({other},'hl7_enabled','1',NOW()),"
        f"({other},'hl7_transport','MLLP',NOW()),({other},'hl7_mllp_host','hl7-receiver',NOW()),"
        f"({other},'hl7_mllp_port','2576',NOW()),({other},'hl7_processing_id','T',NOW());")
    response=page.goto(MODULE+f"/locations.php?facility_id={other}",wait_until="domcontentloaded")
    check(response is not None and response.ok,"Second facility locations loads")
    expect(page.get_by_text("CI Second Room",exact=True)).to_be_visible()
    expect(page.get_by_text("CI Room",exact=True)).to_have_count(0)
    page.goto(MODULE+"/locations.php",wait_until="domcontentloaded")
    expect(page.get_by_text("CI Second Room",exact=True)).to_be_visible()
    print("PASS: Legacy page uses resolved session facility, with isolated location list",flush=True)
    check(page.request.get(MODULE+f"/locations.php?facility_id={inactive}").status==400,"Inactive facility rejected")
    check(page.request.get(MODULE+"/locations.php?facility_id=999999999").status==400,"Unknown facility rejected")
    check(page.request.post(MODULE+f"/locations.php?facility_id={facility}",form={"facility_id":str(other)}).status==400,
          "Conflicting URL/form facility IDs rejected before dispatch")
    check(page.request.get(MODULE+f"/obs_episode.php?facility_id={other}&episode_id={first_episode}").status==404,
          "Cross-facility episode access rejected")
    # Use native intake to register a distinct synthetic patient at facility 2.
    pid=910003
    sql(f"INSERT INTO patient_data (pid,pubpid,fname,lname,DOB,sex) VALUES ({pid},'CI-SECOND-MRN','Second','Synthetic','1992-01-01','Female');")
    page.goto(MODULE+f"/intake.php?facility_id={other}&q={pid}",wait_until="domcontentloaded")
    patient=page.locator(f'input[type="radio"][name="pid"][value="{pid}"]')
    patient.check()
    form=page.locator("form").filter(has=patient)
    form.locator('[name="arrival_mode"]').select_option("EMS")
    form.locator('[name="acuity_esi"]').select_option("2")
    form.locator('[name="chief_complaint"]').fill("Synthetic facility isolation")
    form.locator('[name="triage_note"]').fill("Synthetic CI note")
    with page.expect_navigation(wait_until="domcontentloaded"):
        form.locator("button").click()
    second=linked(pid,other)
    check(len(second)==5 and int(second[3])==other,"Second facility native encounter and episode match")
    row=sql(f"SELECT facility_id,endpoint,status,HEX(message_body) FROM oei_hl7_outbound_log WHERE pid={pid};").split("\t")
    check(len(row)==4 and row[:3]==[str(other),"hl7-receiver:2576","PENDING"],"Second facility queues its own configured endpoint")
    header=bytes.fromhex(row[3]).decode().split("\r")[0].split("|")
    check(header[3]=="CI-SECOND","Second facility derives its own sending identity")
    msg=bytes.fromhex(row[3]).decode()
    check(not any(seg.split("|")[0] in ("DG1","NK1","IN1") for seg in msg.split("\r")),
          "Supplemental ADT segments disabled by default")
    eid=int(second[1])
    sql(f"UPDATE patient_data SET contact_relationship='Legacy Emergency Contact',phone_contact='555-0199' WHERE pid={pid};"
        f"UPDATE form_encounter SET sensitivity='' WHERE pid={pid} AND encounter={eid};"
        "INSERT INTO insurance_companies (id,name) VALUES (990001,'CI Insurance');"

        f"INSERT INTO billing (pid,encounter,code_type,code,code_text,activity,authorized) VALUES "
        f"({pid},{eid},'ICD10','E11.9','Type 2 diabetes without complications',1,1),"
        f"({pid},{eid},'ICD10','I10','Inactive diagnosis',0,1),"
        f"({pid},{eid},'CPT4','99281','Procedure, not a diagnosis',1,1);"
        f"INSERT INTO oei_settings (facility_id,setting_key,setting_value,updated_datetime) VALUES "
        f"({other},'hl7_include_diagnoses','1',NOW()),({other},'hl7_include_insurance','1',NOW()),({other},'hl7_include_contacts','1',NOW());")
    author_native_supplemental_data(page,other,pid,eid)
    page.goto(MODULE+f"/ed_board.php?facility_id={other}",wait_until="domcontentloaded")
    clinical_row=page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{second[0]}"]'))
    with page.expect_navigation(wait_until="domcontentloaded"):
        clinical_row.locator('button[name="action"][value="stamp_provider"]').click()
    msg=bytes.fromhex(sql(f"SELECT HEX(message_body) FROM oei_hl7_outbound_log WHERE episode_id={int(second[0])} AND event_type='A08' ORDER BY id DESC LIMIT 1;")).decode()
    fields=[line.split("|") for line in msg.split("\r") if line]
    kinds=[f[0] for f in fields]
    check(kinds.index("PID")<kinds.index("NK1")<kinds.index("PV1")<kinds.index("DG1")<kinds.index("IN1"),
          "Supplemental segments follow ADT_A01 structure")
    diagnoses=[f for f in fields if f[0]=="DG1"]
    check(len(diagnoses)==2 and {d[3].split("^")[0] for d in diagnoses}=={"E11.9","I10"}
          and all(d[6]=="U" for d in diagnoses),
          "Native linked medical problem and authorized billing diagnosis exported, inactive and procedure rows excluded")
    coverage=[f for f in fields if f[0]=="IN1"]
    check(len(coverage)==1 and coverage[0][2]=="^CI Plan" and coverage[0][36]=="CI-POLICY"
          and coverage[0][3]=="990001^^^CI-SECOND" and coverage[0][22]=="1"
          and coverage[0][23]=="","Effective insurance excludes future coverage and uses IN1-22 priority")
    contacts=[f for f in fields if f[0]=="NK1"]
    check(len(contacts)==1 and contacts[0][2]=="Synthetic^Intake" and contacts[0][7]=="E^Emergency contact^HL70131",
          "Native structured emergency contact takes precedence over legacy demographic text")
    for table,page_name in (("oei_hl7_outbound_log","hl7_log.php"),("oei_hl7_oru_outbound_log","hl7_oru_log.php"),("oei_hl7_mdm_outbound_log","hl7_mdm_log.php")):
        log_id=int(sql(f"SELECT MIN(id) FROM {table} WHERE facility_id={facility};"))
        response=page.request.get(MODULE+f"/{page_name}?facility_id={other}&raw={log_id}")
        check(response.status==404,f"{page_name} refuses raw log from another facility")
    # No test listener at the deliberately distinct endpoint; keep it disabled.
    sql(f"UPDATE oei_settings SET setting_value='0' WHERE facility_id={other} AND setting_key='hl7_enabled';")
    page.goto(MODULE+f"/locations.php?facility_id={facility}",wait_until="domcontentloaded")
    expect(page.get_by_text("CI Second Room",exact=True)).to_have_count(0)
    print("PASS: Switch back to first facility without mixing context or interface data",flush=True)

    # Exercise native schedule-facility restrictions on the authenticated test
    # account; retain its admin ACL so this isolates the facility restriction.
    uid=int(sql("SELECT id FROM users WHERE username='admin';"))
    old_facility=sql(f"SELECT facility_id FROM users WHERE id={uid};")
    sql(f"UPDATE users SET facility_id={facility} WHERE id={uid};"
        f"DELETE FROM users_facility WHERE tablename='users' AND table_id={uid};"
        f"INSERT INTO users_facility (tablename,table_id,facility_id) VALUES ('users',{uid},{facility});"
        "INSERT INTO globals (gl_name,gl_index,gl_value) VALUES ('restrict_user_facility',0,'1') "
        "ON DUPLICATE KEY UPDATE gl_value='1';")
    try:
        check(page.request.get(MODULE+f"/locations.php?facility_id={other}").status==403,
              "Native restricted account cannot open another facility")
        for path in ("settings.php","hl7_log.php","hl7_oru_log.php","hl7_mdm_log.php","ed_board.php","ip/board.php","al/board.php","hbc/board.php"):
            check(page.request.get(MODULE+f"/{path}?facility_id={other}").status==403,
                  f"Facility restriction applies before {path} dispatch")
        page.goto(MODULE+f"/multi_facility.php?facility_id={facility}",wait_until="domcontentloaded")
        expect(page.get_by_text("CI Second Institution",exact=True)).to_have_count(0)
        expect(page.get_by_text("CI Institution",exact=True).first).to_be_visible()
        page.goto(MODULE+f"/facility_directory.php?facility_id={facility}",wait_until="domcontentloaded")
        expect(page.get_by_text("CI Second Institution",exact=True)).to_have_count(0)
        print("PASS: Restricted account sees only allowed facility aggregates and directory entries",flush=True)
        sql(f"INSERT INTO users_facility (tablename,table_id,facility_id) VALUES ('users',{uid},{other});")
        check(page.request.get(MODULE+f"/locations.php?facility_id={other}").status==200,
              "Explicit native schedule assignment grants second facility access")
    finally:
        sql(f"DELETE FROM users_facility WHERE tablename='users' AND table_id={uid};"
            f"UPDATE users SET facility_id={int(old_facility or 0)} WHERE id={uid};"
            "UPDATE globals SET gl_value='0' WHERE gl_name='restrict_user_facility' AND gl_index=0;")
        page.goto(MODULE+f"/locations.php?facility_id={facility}",wait_until="domcontentloaded")


def verify_role_permissions(browser, facility):
    """Use actual native ACL groups and independent authenticated sessions."""
    other=int(sql("SELECT id FROM facility WHERE facility_code='CI-SECOND';"))
    episode,eid=map(int,sql(f"SELECT id,eid FROM oei_episode WHERE facility_id={other} AND pid=910003 AND status='ACTIVE';").split("\t"))
    sql(f"UPDATE form_encounter SET sensitivity='high' WHERE pid=910003 AND encounter={eid};"
        "UPDATE globals SET gl_value='1' WHERE gl_name='restrict_user_facility' AND gl_index=0;")
    try:
        for index,(group,role,provider) in enumerate((("doc","physician",1),("clin","nurse",0),("front","registration",0))):
            username=f"ci_{role}"
            # Only the disposable CI database is used. The existing ephemeral
            # test password hash is copied into each independent native login.
            uid=920001+index
            aro=920001+index
            sql(f"INSERT INTO users (id,username,password,authorized,active,lname,fname,facility_id,calendar,cal_ui) "
                f"VALUES ({uid},'{username}','NoLongerUsed',{provider},1,'Synthetic','{role}',{other},1,3);"
                f"INSERT INTO users_secure (id,username,password,last_update_password) "
                f"SELECT {uid},'{username}',password,NOW() FROM users_secure WHERE username='admin';"
                f"INSERT INTO `groups` (id,name,user) SELECT {uid},name,'{username}' FROM `groups` WHERE user='admin' LIMIT 1;"
                f"INSERT INTO gacl_aro (id,section_value,value,order_value,name,hidden) "
                f"VALUES ({aro},'users','{username}',10,'CI {role}',0);"
                f"INSERT INTO gacl_groups_aro_map (group_id,aro_id) SELECT id,{aro} FROM gacl_aro_groups WHERE value='{group}';"
                f"INSERT INTO users_facility (tablename,table_id,facility_id) VALUES ('users',{uid},{other});")
            check(sql(f"SELECT COUNT(*) FROM gacl_groups_aro_map WHERE aro_id={aro};")=="1",f"{role} has one native ACL group")
            context=browser.new_context(ignore_https_errors=True)
            try:
                role_page=context.new_page()
                role_page.goto(BASE+"/interface/login/login.php?site=default",wait_until="domcontentloaded")
                role_page.locator('[name="authUser"]').fill(username)
                role_page.locator('[name="clearPass"]').fill(os.environ["OPENEMR_TEST_PASSWORD"])
                role_page.locator("#login-button").click()
                role_page.locator("#mainMenu").wait_for(state="attached",timeout=60000)
                for path in ("ed_board.php","locations.php","hl7_log.php"):
                    check(role_page.request.get(MODULE+f"/{path}?facility_id={facility}").status==403,
                          f"{role} cannot open another facility")
                for path in ("hl7_log.php","hl7_oru_log.php","hl7_mdm_log.php"):
                    check(role_page.request.get(MODULE+f"/{path}?facility_id={other}").status==403,
                          f"{role} cannot open administrative HL7 logs")
                board=MODULE+f"/ed_board.php?facility_id={other}"
                role_page.goto(board,wait_until="domcontentloaded")
                patient_row=role_page.locator(f'tr:has(input[name="episode_id"][value="{episode}"])')
                expect(patient_row).to_have_count(1 if role=="physician" else 0)
                documents=MODULE+f"/episode_documents.php?facility_id={other}&episode_id={episode}"
                expected=200 if role=="physician" else 404
                check(role_page.request.get(documents).status==expected,
                      f"{role} native ACL controls sensitive episode access")
                if role=="nurse":
                    sql(f"UPDATE form_encounter SET sensitivity='normal' WHERE pid=910003 AND encounter={eid};")
                    try:
                        role_page.goto(board,wait_until="domcontentloaded")
                        expect(patient_row).to_have_count(1)
                        check(role_page.request.get(documents).status==200,"Clinician can open permitted normal encounter")
                    finally:
                        sql(f"UPDATE form_encounter SET sensitivity='high' WHERE pid=910003 AND encounter={eid};")
            finally:
                context.close()
    finally:
        sql(f"UPDATE form_encounter SET sensitivity='' WHERE pid=910003 AND encounter={eid};"
            "UPDATE globals SET gl_value='0' WHERE gl_name='restrict_user_facility' AND gl_index=0;")
    print("PASS: actual physician, clinician and front-office ACL sessions",flush=True)


def main():
    if os.environ.get("INSTITUTIONAL_ACCEPTANCE") != "1" or os.environ.get("GITHUB_ACTIONS") != "true":
        raise RuntimeError("Run only in the disposable GitHub Actions environment")
    check(sql("SELECT mod_active FROM modules WHERE mod_directory='oe-module-institutional';") == "1",
          "Native module installer registered and enabled the module")
    facility = int(sql("SELECT id FROM facility WHERE inactive=0 ORDER BY id LIMIT 1;"))
    sql(f"UPDATE facility SET facility_code='CI-FAC', name='CI Institution' WHERE id={facility};")
    pids = (910001, 910002)
    check(sql("SELECT COUNT(*) FROM patient_data WHERE pid IN (910001,910002);") == "0",
          "Synthetic fixture IDs are unused")
    sql("""INSERT INTO patient_data (pid,pubpid,fname,lname,DOB,sex)
           VALUES (910001,'910002','Quick','Synthetic','1990-01-01','Male'),
                  (910002,'000CI-02','Intake','Synthetic','1991-01-01','Female');""")
    # Real MLLP receiver on the isolated Compose network. Test processing only.
    sql(f"""INSERT INTO oei_settings (facility_id, setting_key, setting_value, updated_datetime)
           VALUES ({facility},'hl7_enabled','1',NOW()),
                  ({facility},'hl7_transport','MLLP',NOW()),
                  ({facility},'hl7_mllp_host','hl7-receiver',NOW()),
                  ({facility},'hl7_mllp_port','2575',NOW()),
                  ({facility},'hl7_processing_id','T',NOW())
           ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")

    def drain():
        subprocess.run(COMPOSE + ["exec","-T","--user","apache","-w","/var/www/localhost/htdocs/openemr",
            "openemr","php","bin/console","background:services","run","--site=default",
            "--name=oei_hl7_outbound","--force"], check=True)
    
    def events(pid):
        drain()
        rows = sql(f"""SELECT q.event_type, q.status, HEX(q.message_body), HEX(q.ack_body),
                              q.episode_id, COALESCE(e.eid,0), COALESCE(e.pid,0), COALESCE(e.facility_id,0)
                       FROM oei_hl7_outbound_log q
                       LEFT JOIN oei_episode e ON e.id=q.episode_id
                       WHERE q.pid={int(pid)} ORDER BY q.id;""")
        result = []
        for row in rows.splitlines():
            event, status, message_hex, ack_hex, episode_id, encounter, linked_pid, linked_facility = row.split("\t")
            check(int(encounter)>0 and int(linked_pid)==int(pid) and int(linked_facility)==facility,
                  f"{event} outbound log references its originating patient, encounter and facility")
            check(status == "SENT", f"{event} delivered successfully")
            message = bytes.fromhex(message_hex).decode()
            ack = bytes.fromhex(ack_hex).decode()
            msh = message.split("\r")[0].split("|")
            check(msh[8].split("^")[1] == event and msh[10] == "T",
                  f"{event} message type and test processing ID")
            check(f"MSA|AA|{msh[9]}\r" in ack, f"{event} ACK matches message control ID")
            segments = {s.split("|")[0]: s.split("|") for s in message.split("\r") if s}
            mrn = sql(f"SELECT pubpid FROM patient_data WHERE pid={int(pid)};")
            check(segments["PID"][3] == f"{mrn}^^^CI-FAC^MR~{pid}^^^CI-FAC^PI",
                  f"{event} preserves native MRN and internal patient ID with typed authority")
            check(msh[3] == "CI-FAC", f"{event} derives sending facility from native facility code")
            check(segments["PV1"][19] == f"{encounter}^^^CI-FAC^VN",
                  f"{event} uses the native encounter identifier")
            check(segments["PID"][18] == f"{episode_id}^^^CI-FAC^AN",
                  f"{event} identifies the institutional episode as the local account")
            result.append(event)
        return result

    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        context = browser.new_context(ignore_https_errors=True)
        page = context.new_page()
        # Keep lifecycle tests deterministic, except for the explicit automatic
        # browser-driven delivery check below.
        native_poll = re.compile(r"/api/background_service/\$run(?:\?|$)")
        block_poll = lambda route: route.abort()
        page.route(native_poll, block_poll)
        try:
            page.goto(BASE + "/interface/login/login.php?site=default", wait_until="domcontentloaded")
            page.locator('[name="authUser"]').fill("admin")
            page.locator('[name="clearPass"]').fill(os.environ["OPENEMR_TEST_PASSWORD"])
            page.locator("#login-button").click()
            page.locator("#mainMenu").wait_for(state="attached", timeout=60000)
            expect(page.locator("#mainMenu").get_by_text("Institutional", exact=True)).to_be_visible(timeout=30000)
            board = MODULE + f"/ed_board.php?facility_id={facility}"
            intake = MODULE + f"/intake.php?facility_id={facility}&q={pids[1]}"

            def find_mrn(mrn):
                response = page.goto(board, wait_until="domcontentloaded")
                check(response is not None and response.ok, "ED board returns HTTP success")
                lookup = page.locator("#quick-arrival-lookup")
                lookup.locator('[name="mrn"]').fill(mrn)
                with page.expect_navigation(wait_until="domcontentloaded"):
                    lookup.locator("button").click()

            def quick_arrival(pid):
                mrn = {pids[0]:"910002", pids[1]:"000CI-02"}[pid]
                find_mrn(mrn)
                form = page.locator("#quick-arrival-confirm")
                expect(form).to_have_count(1)
                expect(page.locator("#quick-arrival-patient")).to_contain_text("1990-01-01" if pid == pids[0] else "1991-01-01")
                expect(page.locator("#quick-arrival-patient")).to_contain_text(mrn)
                form.locator('[name="confirm_identity"]').check()
                form.locator('[name="chief_complaint"]').fill("Synthetic CI arrival")
                form.locator('[name="acuity_esi"]').select_option("3")
                with page.expect_navigation(wait_until="domcontentloaded"):
                    form.locator("button").click()

            find_mrn("910001")
            expect(page.locator("#quick-arrival-confirm")).to_have_count(0)
            check(counts(pids[0]) == (0,0,0,0), "Internal PID never falls back to patient lookup")
            find_mrn("000CI-02")
            expect(page.locator("#quick-arrival-patient")).to_contain_text("1991-01-01")
            expect(page.locator("#quick-arrival-patient")).to_contain_text("000CI-02")
            check(counts(pids[1]) == (0,0,0,0), "Leading-zero alphanumeric MRN lookup does not register")
            sql("UPDATE patient_data SET pubpid='910002' WHERE pid=910002;")
            find_mrn("910002")
            expect(page.locator("#quick-arrival-confirm")).to_have_count(0)
            check(counts(pids[0]) == (0,0,0,0) and counts(pids[1]) == (0,0,0,0), "Duplicate MRN fails closed")
            sql("UPDATE patient_data SET pubpid='000CI-02' WHERE pid=910002;")
            find_mrn("910002")
            expect(page.locator("#quick-arrival-confirm")).to_have_count(1)
            sql("UPDATE patient_data SET DOB='1990-02-01' WHERE pid=910001;")
            form = page.locator("#quick-arrival-confirm")
            form.locator('[name="confirm_identity"]').check()
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            check(counts(pids[0]) == (0,0,0,0), "Changed identity between lookup and confirmation rejected")
            sql("UPDATE patient_data SET DOB='1990-01-01' WHERE pid=910001;")
            quick_arrival(pids[0])
            check(counts(pids[1]) == (0,0,0,0), "Numeric MRN collision with another patient's PID registers correct patient only")
            actual = counts(pids[0])
            print(f"Quick Arrival row counts (encounter, form, episode, WAITING): {actual}", flush=True)
            check(actual == (1, 1, 1, 1), "Quick Arrival creates native encounter, chart form, episode and WAITING status")
            first = linked(pids[0], facility)
            check(len(first) == 5 and first[1] == first[2] and int(first[3]) == facility and first[4] == "EMER",
                  "Native encounter linkage, class and facility match")
            quick_arrival(pids[0])
            check(counts(pids[0]) == (1, 1, 1, 1), "Duplicate Quick Arrival creates no additional records")
            check(sql(f"SELECT status,attempt_count FROM oei_hl7_outbound_log WHERE pid={pids[0]};") ==
                  "PENDING\t0", "Clinical registration queues a message without network delivery")
            # Real authenticated browser poll -> native runner -> CLI child -> MLLP.
            # No host timer, force command or explicit API call in this check.
            page.unroute(native_poll, block_poll)
            try:
                with page.expect_response(lambda r: native_poll.search(r.url) is not None and r.status==200, timeout=150000) as poll:
                    page.reload(wait_until="domcontentloaded")
                results = poll.value.json()["results"]
                check(any(r["name"]=="oei_hl7_outbound" and r["status"]=="executed" for r in results),
                      "Native browser background runner executed ADT worker")
                check(sql(f"SELECT status FROM oei_hl7_outbound_log WHERE pid={pids[0]};")=="SENT",
                      "Automatic native background delivery drains pending ADT without external scheduler")
            finally:
                page.route(native_poll, block_poll)
            check(events(pids[0]) == ["A04"], "Quick Arrival publishes exactly one A04, including duplicate submission")
            
            # Exercise the board's actual status and disposition forms.
            row = page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{first[0]}"]'))
            with page.expect_navigation(wait_until="domcontentloaded"):
                row.locator('button[name="action"][value="stamp_provider"]').click()
            check(events(pids[0]) == ["A04", "A08"], "Provider status emits A08")
            row = page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{first[0]}"]'))
            form = row.locator("form").filter(has=page.locator('input[name="action"][value="set_disposition"]'))
            form.locator('[name="disposition"]').select_option("DISCHARGE")
            page.once("dialog", lambda dialog: dialog.accept())
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            check(events(pids[0]) == ["A04", "A08", "A03"], "Discharge emits A03")

            page.goto(intake, wait_until="domcontentloaded")
            page.locator(f'input[type="radio"][name="pid"][value="{pids[1]}"]').check()
            form = page.locator('form').filter(has=page.locator('input[type="radio"][name="pid"]'))
            form.locator('[name="arrival_mode"]').select_option("EMS")
            form.locator('[name="acuity_esi"]').select_option("2")
            form.locator('[name="chief_complaint"]').fill("Synthetic CI intake")
            form.locator('[name="triage_note"]').fill("Synthetic triage note")
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            check(counts(pids[1]) == (1, 1, 1, 1), "Episode Intake creates real native records")
            second = linked(pids[1], facility)
            check(len(second) == 5 and second[1] == second[2] and second[4] == "EMER",
                  "Episode Intake has a valid native chart link")
            check(sql(f"SELECT arrival_mode,triage_note FROM oei_episode WHERE pid={pids[1]};") ==
                  "EMS\tSynthetic triage note", "Episode Intake retains submitted metadata")
            check(events(pids[1]) == ["A04"], "Episode Intake emits A04")
            sql(f"UPDATE oei_settings SET setting_value='0' WHERE facility_id={facility} AND setting_key='hl7_enabled';")
            quick_arrival(pids[0])
            check(counts(pids[0]) == (2, 2, 2, 2), "Registration still works with HL7 disabled")
            check(events(pids[0]) == ["A04", "A08", "A03"], "Disabled HL7 emits no additional message")

            # A deliberately nonconforming receiver: strict by default,
            # explicit facility-level compatibility setting for the next send.
            sql(f"""UPDATE oei_settings SET setting_value='1' WHERE facility_id={facility} AND setting_key='hl7_enabled';
                    INSERT INTO oei_settings (facility_id, setting_key, setting_value, updated_datetime)
                    VALUES ({facility},'hl7_sending_app','CI-MISMATCH',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")

            def stamp_provider():
                page.goto(board, wait_until="domcontentloaded")
                row = page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{second[0]}"]'))
                with page.expect_navigation(wait_until="domcontentloaded"):
                    row.locator('button[name="action"][value="stamp_provider"]').click()

            stamp_provider()
            drain()
            check(sql(f"SELECT status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "NACK", "Strict default rejects mismatched MSA-2")
            sql(f"""INSERT INTO oei_settings (facility_id, setting_key, setting_value, updated_datetime)
                    VALUES ({facility},'hl7_ack_validate_control_id','0',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")
            stamp_provider()
            drain()
            check(sql(f"SELECT status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "SENT", "Facility compatibility setting accepts AA with mismatched MSA-2")
            sql(f"""UPDATE oei_settings SET setting_value='CI-COMMIT' WHERE facility_id={facility} AND setting_key='hl7_sending_app';
                    UPDATE oei_settings SET setting_value='1' WHERE facility_id={facility} AND setting_key='hl7_ack_validate_control_id';""")
            stamp_provider()
            drain()
            check(sql(f"SELECT status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "SENT", "Default positive allowlist accepts CA with matching control ID")
            sql(f"""INSERT INTO oei_settings (facility_id, setting_key, setting_value, updated_datetime)
                    VALUES ({facility},'hl7_ack_accepted_codes','AA',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")
            stamp_provider()
            drain()
            check(sql(f"SELECT status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "NACK", "AA-only configuration does not accept CA")
            sql(f"""UPDATE oei_settings SET setting_value='CI-DROP' WHERE facility_id={facility} AND setting_key='hl7_sending_app';""")
            stamp_provider()
            before = sql(f"SELECT HEX(message_body) FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;")
            drain()
            check(sql(f"SELECT status,attempt_count FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "RETRY\t1", "Transport failure retains a retryable message")
            sql(f"UPDATE oei_hl7_outbound_log SET next_attempt_datetime=NOW() WHERE pid={pids[1]} AND status='RETRY';")
            drain()
            check(sql(f"SELECT status,attempt_count,HEX(message_body) FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "SENT\t2\t" + before, "Retry preserves exact payload and increments attempt count")

            # Configurable retry ceiling and interval.
            sql(f"""INSERT INTO oei_settings (facility_id,setting_key,setting_value,updated_datetime)
                    VALUES ({facility},'hl7_max_attempts','1',NOW()),
                           ({facility},'hl7_retry_interval_seconds','90',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")
            stamp_provider()
            drain()
            terminal = sql(f"SELECT id,status,attempt_count,HEX(message_body) FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;").split("\t")
            check(terminal[1:3] == ["ERROR","1"], "Facility maximum attempt setting stops automatic retry")
            page.goto(MODULE + f"/hl7_log.php?facility_id={facility}", wait_until="domcontentloaded")
            retry_form = page.locator("form").filter(has=page.locator(f'input[name="log_id"][value="{terminal[0]}"]'))
            expect(retry_form).to_have_count(1)
            page.once("dialog", lambda dialog: dialog.accept())
            with page.expect_navigation(wait_until="domcontentloaded"):
                retry_form.locator("button").click()
            check(sql(f"SELECT status,attempt_count,HEX(message_body) FROM oei_hl7_outbound_log WHERE id={int(terminal[0])};") ==
                  "PENDING\t1\t" + terminal[3], "Operator requeue preserves payload and lifetime count")
            drain()
            check(sql(f"SELECT status,attempt_count FROM oei_hl7_outbound_log WHERE id={int(terminal[0])};") ==
                  "SENT\t2", "Manual retry permits another attempt beyond the automatic limit")

            sql(f"UPDATE oei_settings SET setting_value='3' WHERE facility_id={facility} AND setting_key='hl7_max_attempts';")
            stamp_provider()
            drain()
            check(sql(f"SELECT status,TIMESTAMPDIFF(SECOND,last_attempt_datetime,next_attempt_datetime) FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;").split("\t")[0] ==
                  "RETRY", "Automatic retry scheduled")
            delay = int(sql(f"SELECT TIMESTAMPDIFF(SECOND,last_attempt_datetime,next_attempt_datetime) FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;"))
            check(90 <= delay <= 95, "Configured retry interval is respected")
            sql(f"UPDATE oei_hl7_outbound_log SET next_attempt_datetime=NOW() WHERE pid={pids[1]} AND status='RETRY';")
            drain()

            # Exercise existing board location and observation forms.
            sql(f"""UPDATE oei_settings SET setting_value='OE-INSTITUTIONAL' WHERE facility_id={facility} AND setting_key='hl7_sending_app';
                    INSERT INTO oei_location (facility_id,code,name,location_type,unit_name)
                    VALUES ({facility},'CI-ROOM','CI Room','ROOM','CI ED');""")
            loc_id = sql(f"SELECT id FROM oei_location WHERE facility_id={facility} AND code='CI-ROOM';")
            page.goto(board, wait_until="domcontentloaded")
            row = page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{second[0]}"]'))
            form = row.locator("form").filter(has=page.locator('input[name="action"][value="assign_location"]'))
            form.locator('[name="location_id"]').select_option(loc_id)
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            drain()
            check(sql(f"SELECT event_type,status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "A02\tSENT", "ED room assignment emits A02")
            # Move from one known room to another, then verify both PL fields.
            sql(f"INSERT INTO oei_location (facility_id,code,name,location_type,unit_name) "
                f"VALUES ({facility},'CI-ROOM-2','CI Room 2','ROOM','CI ED');")
            second_loc=sql(f"SELECT id FROM oei_location WHERE facility_id={facility} AND code='CI-ROOM-2';")
            page.goto(board,wait_until="domcontentloaded")
            row=page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{second[0]}"]'))
            form=row.locator("form").filter(has=page.locator('input[name="action"][value="assign_location"]'))
            form.locator('[name="location_id"]').select_option(second_loc)
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            drain()
            msg=bytes.fromhex(sql(f"SELECT HEX(message_body) FROM oei_hl7_outbound_log WHERE episode_id={int(second[0])} AND event_type='A02' ORDER BY id DESC LIMIT 1;")).decode()
            parts={line.split("|")[0]:line.split("|") for line in msg.split("\r") if line}
            check(parts["PV1"][3]=="CI ED^CI-ROOM-2^^CI-FAC" and parts["PV1"][6]=="CI ED^CI-ROOM^^CI-FAC",
                  "A02 reports new and prior assigned location")
            check(parts["MSH"][17]=="UNICODE UTF-8" and len(parts["MSH"][6])==19,"ADT declares UTF-8 and offset")
            check(parts["EVN"][5]!="","A02 records the operator")
            # Deliberately separate the ED visit start from the actual OBS event.
            sql(f"UPDATE oei_episode SET start_datetime=DATE_SUB(NOW(),INTERVAL 2 HOUR) WHERE id={int(second[0])};")
            row = page.locator("tr").filter(has=page.locator(f'input[name="episode_id"][value="{second[0]}"]'))
            form = row.locator("form").filter(has=page.locator('input[name="action"][value="start_obs"]'))
            with page.expect_navigation(wait_until="domcontentloaded"):
                form.locator("button").click()
            drain()
            check(sql(f"SELECT event_type,status FROM oei_hl7_outbound_log WHERE pid={pids[1]} ORDER BY id DESC LIMIT 1;") ==
                  "A01\tSENT", "Observation start emits A01")
            check(sql(f"SELECT type FROM oei_episode WHERE id={int(second[0])};") == "OBS",
                  "Observation conversion preserves existing episode")
            obs_msg=bytes.fromhex(sql(f"SELECT HEX(message_body) FROM oei_hl7_outbound_log WHERE episode_id={int(second[0])} AND event_type='A01' ORDER BY id DESC LIMIT 1;")).decode()
            obs_fields={line.split("|")[0]:line.split("|") for line in obs_msg.split("\r") if line}
            check(obs_fields["EVN"][6]!=obs_fields["PV1"][44] and obs_fields["EVN"][5]!="",
                  "Observation conversion event timestamp differs from ED visit start and includes operator")

            # Opt in to pending events and drive existing planning screens.
            sql(f"""INSERT INTO oei_settings (facility_id,setting_key,setting_value,updated_datetime)
                    VALUES ({facility},'hl7_event_codes','A01,A02,A03,A04,A08,A14,A15,A16,A25,A26,A27',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")
            plan_url = MODULE + f"/disposition.php?facility_id={facility}&episode_id={second[0]}"
            transfer_url = MODULE + f"/transfers.php?facility_id={facility}&episode_id={second[0]}"
            def pending_events():
                return sql(f"SELECT event_type FROM oei_hl7_outbound_log WHERE episode_id={int(second[0])} AND event_type IN ('A14','A15','A16','A25','A26','A27') ORDER BY id;").splitlines()

            def disposition(code):
                page.goto(plan_url, wait_until="domcontentloaded")
                form = page.locator("form").filter(has=page.locator('select[name="disposition_code"]'))
                form.locator('[name="disposition_code"]').select_option(code)
                with page.expect_navigation(wait_until="domcontentloaded"):
                    form.locator('button[type="submit"],button:not([type])').click()

            disposition("ADMIT")
            check(pending_events() == ["A14"], "Admission plan queues A14")
            disposition("ADMIT")
            check(pending_events() == ["A14"], "Repeated plan save does not duplicate event")
            disposition("DISCHARGE")
            check(pending_events() == ["A14","A27","A16"], "Replacement plan cancels pending admit and queues pending discharge")
            disposition("ADMIT")
            check(pending_events() == ["A14","A27","A16","A25","A14"], "Replacement plan cancels pending discharge")

            def transfer(status):
                page.goto(transfer_url, wait_until="domcontentloaded")
                form = page.locator("form").filter(has=page.locator('select[name="transfer_type"]'))
                form.locator('[name="transfer_type"]').select_option("TRANSFER")
                form.locator('[name="receiving_name"]').fill("CI Receiving Facility")
                form.locator('[name="status"]').select_option(status)
                with page.expect_navigation(wait_until="domcontentloaded"):
                    form.locator('button[type="submit"],button:not([type])').click()

            transfer("PENDING")
            transfer("CANCELLED")
            check(pending_events() == ["A14","A27","A16","A25","A14","A15","A26"], "Transfer request and cancellation queue A15/A26")
            drain()
            check(sql(f"SELECT COUNT(*) FROM oei_hl7_outbound_log WHERE episode_id={int(second[0])} AND event_type IN ('A14','A15','A16','A25','A26','A27') AND status='SENT';") ==
                  "7", "All pending events delivered by native worker")

            # OE-06: a stale inactive HTTP endpoint must not prevent MLLP
            # settings from submitting. Test with actual installed form.
            sql(f"""INSERT INTO oei_settings (facility_id,setting_key,setting_value,updated_datetime)
                    VALUES ({facility},'hl7_http_url','mirth.example.com/hl7',NOW())
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value);""")
            settings_url = MODULE + f"/settings.php?facility_id={facility}"
            page.goto(settings_url, wait_until="domcontentloaded")
            form = page.locator("#oei-settings-form")
            expect(form).to_have_count(1)
            expect(form.locator('[name="hl7_transport"]')).to_have_value("MLLP")
            expect(form.locator('[name="hl7_http_url"]')).to_be_disabled()
            # Re-enable just the hidden control to reproduce the original
            # HTML constraint-validation failure without changing the server.
            form.locator('[name="hl7_http_url"]').evaluate("(el) => el.disabled = false")
            check(form.evaluate("(el) => !el.checkValidity() && el.querySelector('[name=hl7_http_url]').validity.typeMismatch"),
                  "Reproduced original hidden HTTP URL validation blocker")
            form.locator('[name="hl7_http_url"]').evaluate("(el) => el.disabled = true")
            form.locator('[name="hl7_mllp_port"]').fill("2576")
            form.locator('[name="hl7_mllp_ack_timeout"]').fill("47")
            form.locator('[name="hl7_ack_accepted_codes"]').select_option("AA,CA")
            form.locator('[name="hl7_enabled"]').uncheck()
            invalid = form.evaluate("(el) => Array.from(el.elements).filter(x => x.willValidate && !x.validity.valid).map(x => x.name)")
            check(not invalid, "MLLP settings form has no invalid controls: " + str(invalid))
            with page.expect_request(lambda r: r.method == "POST" and "/settings.php" in r.url):
                with page.expect_navigation(wait_until="domcontentloaded"):
                    form.get_by_role("button", name="Save Settings").click()
            check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_mllp_port';") == "2576",
                  "HL7 settings save through real POST")
            check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_http_url';") == "mirth.example.com/hl7",
                  "Inactive HTTP setting preserved")
            check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_enabled';") == "0",
                  "Unchecked HL7 enabled flag saved")
            page.goto(settings_url, wait_until="domcontentloaded")
            expect(page.locator('[name="hl7_mllp_port"]')).to_have_value("2576")
            expect(page.locator('[name="hl7_mllp_ack_timeout"]')).to_have_value("47")
            expect(page.locator('[name="hl7_enabled"]')).not_to_be_checked()
            page.locator('[name="hl7_transport"]').select_option("HTTP")
            expect(page.locator('[name="hl7_mllp_port"]')).to_be_disabled()
            expect(page.locator('[name="hl7_http_url"]')).to_be_enabled()
            check(page.locator('[name="hl7_http_url"]').evaluate("(el) => el.validity.typeMismatch"),
                  "Active HTTP field still validates")
            page.locator('[name="hl7_http_url"]').fill("https://example.invalid/hl7")
            with page.expect_request(lambda r: r.method == "POST" and "/settings.php" in r.url):
                with page.expect_navigation(wait_until="domcontentloaded"):
                    page.get_by_role("button", name="Save Settings").click()
            check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_http_url';") == "https://example.invalid/hl7",
                  "HTTP endpoint saves when selected")
            check(sql(f"SELECT setting_value FROM oei_settings WHERE facility_id={facility} AND setting_key='hl7_mllp_port';") == "2576",
                  "Inactive MLLP configuration preserved")
            verify_oru_export(page, facility, pids[0], int(first[1]), int(first[0]))
            verify_mdm_export(page, facility, pids[0], int(first[1]), int(first[0]))
            verify_icd10_import(page, facility)
            verify_laboratory_catalog(page, facility)
            verify_facility_context(page, facility, int(first[0]))
            verify_role_permissions(browser, facility)
        except Exception:
            page.screenshot(path="acceptance-failure.png", full_page=True)
            raise
        finally:
            browser.close()


if __name__ == "__main__":
    main()
