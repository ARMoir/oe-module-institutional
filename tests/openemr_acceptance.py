"""Browser acceptance tests against a disposable, installed OpenEMR release."""
import os
import subprocess
from pathlib import Path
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


def main():
    if os.environ.get("INSTITUTIONAL_ACCEPTANCE") != "1" or os.environ.get("GITHUB_ACTIONS") != "true":
        raise RuntimeError("Run only in the disposable GitHub Actions environment")
    check(sql("SELECT mod_active FROM modules WHERE mod_directory='oe-module-institutional';") == "1",
          "Native module installer registered and enabled the module")
    facility = int(sql("SELECT id FROM facility WHERE inactive=0 ORDER BY id LIMIT 1;"))
    pids = (910001, 910002)
    check(sql("SELECT COUNT(*) FROM patient_data WHERE pid IN (910001,910002);") == "0",
          "Synthetic fixture IDs are unused")
    sql("""INSERT INTO patient_data (pid,pubpid,fname,lname,DOB,sex)
           VALUES (910001,'CI-910001','Quick','Synthetic','1990-01-01','Male'),
                  (910002,'CI-910002','Intake','Synthetic','1991-01-01','Female');""")
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        context = browser.new_context(ignore_https_errors=True)
        page = context.new_page()
        try:
            page.goto(BASE + "/interface/login/login.php?site=default", wait_until="domcontentloaded")
            page.locator('[name="authUser"]').fill("admin")
            page.locator('[name="clearPass"]').fill(os.environ["OPENEMR_TEST_PASSWORD"])
            page.locator("#login-button").click()
            page.locator("#mainMenu").wait_for(state="attached", timeout=60000)
            board = MODULE + f"/ed_board.php?facility_id={facility}"
            intake = MODULE + f"/intake.php?facility_id={facility}&q={pids[1]}"

            def quick_arrival(pid):
                response = page.goto(board, wait_until="domcontentloaded")
                check(response is not None and response.ok, "ED board returns HTTP success")
                form = page.locator('form').filter(has=page.locator('input[name="action"][value="arrival"]'))
                expect(form).to_have_count(1)
                form.locator('[name="pid"]').fill(str(pid))
                form.locator('[name="chief_complaint"]').fill("Synthetic CI arrival")
                form.locator('[name="acuity_esi"]').select_option("3")
                with page.expect_navigation(wait_until="domcontentloaded"):
                    form.locator("button").click()

            quick_arrival(pids[0])
            actual = counts(pids[0])
            print(f"Quick Arrival row counts (encounter, form, episode, WAITING): {actual}", flush=True)
            check(actual == (1, 1, 1, 1), "Quick Arrival creates native encounter, chart form, episode and WAITING status")
            first = linked(pids[0], facility)
            check(len(first) == 5 and first[1] == first[2] and int(first[3]) == facility and first[4] == "EMER",
                  "Native encounter linkage, class and facility match")
            quick_arrival(pids[0])
            check(counts(pids[0]) == (1, 1, 1, 1), "Duplicate Quick Arrival creates no additional records")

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
        except Exception:
            page.screenshot(path="acceptance-failure.png", full_page=True)
            raise
        finally:
            browser.close()


if __name__ == "__main__":
    main()
