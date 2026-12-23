"""Headless checks against the live HR portal, including a failed overview request."""
import json
import sys
import time
from pathlib import Path

import httpx
from playwright.sync_api import expect, sync_playwright

from tests.phase9.run import Benchmark
from tests.phase9.stage import API, BACKEND, configure, record


def check(browser, language, mode, token):
    messages = json.loads((BACKEND.parent / "frontend/main/src/i18n/locales" / language / "matching.json").read_text())
    page = browser.new_page(viewport={"width": 1440 if language == "en" else 390, "height": 940})
    page.add_init_script(f"""
        localStorage.setItem('syriatel-tms:access-token', {json.dumps(token)});
        localStorage.setItem('syriatel-tms:lang', '{language}');
    """)
    program = 9 if mode == "open" else 1
    url = f"http://127.0.0.1:5182/hr/applicants?tab=matching&program={program}"
    if mode == "pending":
        page.route("**/matching/runs", lambda route: route.abort("timedout"))
    start = time.monotonic()
    page.goto(url, wait_until="domcontentloaded")
    generate = page.get_by_role("button", name=messages["generate"], exact=True)
    if mode == "pending":
        page.get_by_role("alert").filter(has_text=messages["loadError"]).first.wait_for()
        expect(generate).to_be_disabled()
        page.unroute("**/matching/runs")
        retry = page.get_by_role("button", name=messages["retry"], exact=True).first
        retry.focus()
        retry.press("Enter")
    if mode == "results":
        page.get_by_text(messages["solverStatus"], exact=True).wait_for()
        expect(generate).to_be_enabled()
        expect(page.get_by_text("hybrid-v1", exact=True)).to_be_visible()
    else:
        reason = "applications_pending" if mode == "pending" else "reviews_pending"
        page.get_by_text(messages["errors"][reason], exact=True).wait_for()
        expect(generate).to_be_disabled()
    elapsed = time.monotonic() - start
    expect(page.locator("html")).to_have_attribute("dir", "rtl" if language == "ar" else "ltr")
    if mode == "open":
        queue = messages["queue"]
        start = time.monotonic()
        page.get_by_role("button", name=messages["gate"]["review"], exact=True).press("Enter")
        inspect = page.get_by_role("article").filter(
            has=page.get_by_text(queue["open"], exact=True)
        ).get_by_role("button", name=queue["inspect"], exact=True).first
        inspect.wait_for()
        opened = time.monotonic()
        inspect.press("Enter")
        dialog = page.get_by_role("dialog")
        dialog.get_by_text(queue["reasons"]["unresolved_major"], exact=True).wait_for()
        dialog.get_by_role("textbox", name=queue["reason"]).fill("Synthetic evidence check found a distinct degree.")
        dialog.get_by_role("button", name=queue["decline"], exact=True).press("Enter")
        dialog.get_by_role("button", name=queue["confirm"]["decline"], exact=True).press("Enter")
        page.get_by_text(queue["saved"], exact=True).first.wait_for()
        record(root, f"scripted-review-{language}", queue_s=opened - start,
               total_s=time.monotonic() - opened)
    record(root, f"browser-{mode}-{language}", total_s=elapsed)
    page.close()


if __name__ == "__main__":
    root = configure(Path(sys.argv[1]))
    with httpx.Client(base_url=API + "/", timeout=30, trust_env=False,
                      headers={"Accept": "application/json"}) as client, sync_playwright() as playwright:
        stage = Benchmark(root, client)
        stage.login("HR")
        browser = playwright.chromium.launch(executable_path="/usr/bin/chromium")
        for language in ("en", "ar"):
            check(browser, language, sys.argv[2], client.headers["Authorization"].split()[1])
        browser.close()
        if sys.argv[2] == "open":
            stage.program = 9
            counts = stage.matching("reviews")["counts"]
            if counts["open_rules"] != 14998 or counts["declined"] != 2:
                raise RuntimeError("Review actions had unexpected scope")
            stage.blocked("reviews_pending")
            record(root, "after-reviews", counts=counts)
