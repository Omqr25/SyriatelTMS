import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom";
import api from "../../../Api/axios";
import i18n from "../../../i18n";
import HistoricalRecordsPage from "./HistoricalRecordsPage";

vi.mock("../../../Api/axios", () => ({ default: { get: vi.fn() } }));

const base = "hr/historical-records/7";
const program = { id: 7, name: "Archived cohort", lifecycle_phase: "completed", start_date: "2026-03-01", end_date: "2026-04-01" };
const applicant = { id: 32, full_name: "Former Applicant", status: "pending", gpa: 88 };
const overview = { program, applicants: 1, trainees: 0, english_recorded: 1, english_missing: 0 };

function Location() {
  return <output data-testid="location">{useLocation().search}</output>;
}

function open(path) {
  render(<MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <Routes>
      <Route path="/hr/historical-records/:programId" element={<><Location /><HistoricalRecordsPage /></>} />
    </Routes>
  </MemoryRouter>);
}

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
  sessionStorage.clear();
});

it("opens a read-only applicant deep link without using the saved program or the current page of rows", async () => {
  await i18n.changeLanguage("en");
  sessionStorage.setItem("syriatel-tms:hr-program", "99");
  api.get.mockImplementation(async url => {
    if (url === base) return { data: overview };
    if (url === `${base}/applicants/32`) return { data: { data: {
      id: 32, english_test_score: 0,
      details: { applicant, attachments: ["cv"], application_form_id: 1, answers: [
        { question_id: 1, prompt: "Preferred subject", text_value: "Networks" },
      ] },
    } } };
    return { data: { data: [], current_page: 1, last_page: 1 } };
  });

  open("/hr/historical-records/7?tab=applicants&record=32");
  await screen.findByText("Former Applicant", { exact: false });
  const detail = within(screen.getByRole("dialog"));
  expect(detail.getByText("Networks")).toBeTruthy();
  expect(detail.getByText("0")).toBeTruthy();
  expect(detail.getByRole("button", { name: /cv/i })).toBeTruthy();
  expect(detail.queryByRole("button", { name: /assign|schedule/i })).toBeNull();
  expect(api.get.mock.calls.every(([url]) => url.startsWith(base))).toBe(true);
  fireEvent.keyDown(document, { key: "Escape" });
  expect(screen.getByTestId("location").textContent).toBe("?tab=applicants");
});

it("renders Arabic attendance tabs and handles an unavailable record without changing the selected scope", async () => {
  await i18n.changeLanguage("ar");
  api.get.mockImplementation(async url => {
    if (url === base) return { data: overview };
    if (url === `${base}/attendance/123`) throw { response: { status: 404 } };
    return { data: { data: [], current_page: 1, last_page: 1 } };
  });
  open("/hr/historical-records/7?tab=attendance&record=123");

  expect(await screen.findByRole("tab", { name: "الحضور", selected: true })).toBeTruthy();
  expect(document.documentElement.dir).toBe("rtl");
  expect(await screen.findByRole("alert")).toBeTruthy();
  expect(screen.getByTestId("location").textContent).toBe("?tab=attendance&record=123");
});
