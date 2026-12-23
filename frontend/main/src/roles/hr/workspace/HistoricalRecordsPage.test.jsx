import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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
  await waitFor(() => expect(screen.getByTestId("location").textContent).toBe("?tab=applicants"));
});

it("renders Arabic attendance tabs and handles an unavailable record without changing the selected scope", async () => {
  await i18n.changeLanguage("ar");
  api.get.mockImplementation(async url => {
    if (url === base) return { data: overview };
    if (url === `${base}/attendance/123`) throw { response: { status: 404 } };
    return { data: { data: [], current_page: 1, last_page: 1 } };
  });
  open("/hr/historical-records/7?tab=attendance&record=123");

  expect(await screen.findByRole("tab", { name: "الغيابات", selected: true })).toBeTruthy();
  expect(document.documentElement.dir).toBe("rtl");
  expect(await screen.findByRole("alert")).toBeTruthy();
  expect(screen.getByTestId("location").textContent).toBe("?tab=attendance&record=123");
});

it.each([
  ["attendance", { id: 12, name: "Trainee Twelve" }, "Trainee Twelve"],
  ["absences", { id: 27, trainee_id: 12, trainee_name: "Trainee Twelve", reason: "Saved absence reason" }, "Saved absence reason"],
  ["leave", { id: 41, trainee: { id: 12, name: "Trainee Twelve" }, status: "accepted", reason: "Saved leave reason" }, "Saved leave reason"],
])("opens and closes the correct %s record from the list and a direct link", async (view, row, detailText) => {
  await i18n.changeLanguage("en");
  const path = `/hr/historical-records/7?tab=attendance&view=${view}`;
  const detailUrl = `${base}/${view}/${row.id}`;
  api.get.mockImplementation(async url => {
    if (url === base) return { data: overview };
    if (url === detailUrl || url === "attendance/trainees/12") return { data: { data: row } };
    if (url.startsWith("attendance/")) return { data: { data: [], meta: { current_page: 1, last_page: 1 } } };
    return { data: { data: url.startsWith(`${base}/${view}?`) ? [row] : [], current_page: 1, last_page: 1 } };
  });

  async function checkDetail() {
    await waitFor(() => expect(within(screen.getByRole("dialog")).getAllByText(detailText, { exact: true })).not.toHaveLength(0));
    expect(api.get).toHaveBeenCalledWith(detailUrl, expect.anything());
    if (view === "attendance") expect(api.get).toHaveBeenCalledWith("attendance/trainees/12", expect.anything());
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.getByTestId("location").textContent).toBe(`?tab=attendance&view=${view}`);
  }

  open(path);
  const action = await screen.findByRole("button", { name: "View Details" });
  fireEvent.focus(action);
  expect(screen.getByText("View Details")).toBeTruthy();
  fireEvent.click(action);
  expect(screen.getByTestId("location").textContent).toBe(`?tab=attendance&view=${view}&record=${row.id}`);
  await checkDetail();
  cleanup();
  api.get.mockClear();
  open(`${path}&record=${row.id}`);
  await checkDetail();
});

it("changes the absence record type and resets it inside the shared filter panel", async () => {
  await i18n.changeLanguage("en");
  api.get.mockImplementation(async url => ({
    data: url === base ? overview : { data: [], current_page: 1, last_page: 1 },
  }));
  open("/hr/historical-records/7?tab=attendance&view=leave");
  const filters = await screen.findByRole("button", { name: /filters/i });
  expect(screen.queryByRole("combobox", { name: "Record Type" })).toBeNull();
  fireEvent.click(filters);
  expect(screen.getByRole("combobox", { name: "Record Type" }).value).toBe("leave");
  fireEvent.click(screen.getByRole("button", { name: "Reset" }));
  expect(screen.getByTestId("location").textContent).toBe("?tab=attendance&view=attendance");
  fireEvent.click(screen.getByRole("button", { name: /filters/i }));
  fireEvent.change(screen.getByRole("combobox", { name: "Record Type" }), { target: { value: "absences" } });
  expect(screen.getByTestId("location").textContent).toBe("?tab=attendance&view=absences");
});

it("reuses the read-only import report and loads both history and rows through the archive program", async () => {
  await i18n.changeLanguage("en");
  const imports = `${base}/english-score-imports`;
  const batch = { id: 8, file_name: "scores.xlsx", program_name: program.name, uploader_name: "HR", confirmed_at: "2026-03-01",
    summary: { counts: { applied: 1 }, matched_rows: 1, total_rows: 1, exception_rows: 1 } };
  api.get.mockImplementation(async url => ({
    data: url === base ? overview : {
      data: url === imports ? [batch] : [{ row_number: 2, email: "saved@example.test", status: "applied" }],
      meta: { total_pages: 1 },
    },
  }));
  open("/hr/historical-records/7");

  await screen.findByText("scores.xlsx");
  fireEvent.click(screen.getByRole("button", { name: /view report/i }));
  const report = within(await screen.findByRole("dialog"));
  expect(await report.findByText("saved@example.test")).toBeTruthy();
  expect(report.getByRole("button", { name: /download exception rows/i })).toBeTruthy();
  expect(api.get).toHaveBeenCalledWith(`${imports}/8/rows`, expect.anything());
  expect(screen.queryByRole("button", { name: /import scores/i })).toBeNull();
});

it("keeps all nine tabs and opens surveys within the historical program", async () => {
  await i18n.changeLanguage("en");
  sessionStorage.setItem("syriatel-tms:hr-program", "99");
  api.get.mockImplementation(async url => url === base
    ? { data: { ...overview, survey_count: 5, can_issue_certificates: true } }
    : { data: { data: [], meta: { total_pages: 1 }, current_page: 1, last_page: 1 } });
  open("/hr/historical-records/7");
  await screen.findByText("Program Surveys (5)");
  expect(screen.getAllByRole("tab")).toHaveLength(9);
  expect(screen.queryByRole("link", { name: /reports|certificates|survey/i })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "View Surveys" }));
  expect(screen.getByTestId("location").textContent).toBe("?tab=surveys");
  await waitFor(() => expect(api.get.mock.calls.some(([url]) => url.startsWith(base + "/surveys?"))).toBe(true));
});

it.each([
  [true, null, true],
  [false, null, false],
  [true, "2026-05-01", false],
])("scopes certificate actions to the selected program (eligible %s, archive %s)", async (eligible, archived, visible) => {
  await i18n.changeLanguage("en");
  api.get.mockImplementation(async url => url === base
    ? { data: { ...overview, program: { ...program, administratively_archived_at: archived }, can_issue_certificates: eligible } }
    : { data: { data: [], current_page: 1, last_page: 1 } });
  open("/hr/historical-records/7?tab=certificates");
  const archive = await screen.findByRole("link", { name: "Certificate Archive" });
  expect(archive.getAttribute("href")).toBe("/hr/certificates?tab=archive&archiveProgram=7&training_program_id=7");
  const issue = screen.queryByRole("link", { name: /issue certificates/i });
  expect(Boolean(issue)).toBe(visible);
  if (visible) expect(issue.getAttribute("href")).toBe("/hr/certificates?tab=issuance&program=7&training_program_id=7");
});

it("lets HR view and copy application questions from the historical overview", async () => {
  await i18n.changeLanguage("en");
  const writeText = vi.fn().mockResolvedValue(undefined);
  Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
  api.get.mockImplementation(async url => {
    if (url === base) return { data: { ...overview, application_questions_count: 1 } };
    if (url === `${base}/application-form`) return {
      data: {
        form: {
          id: 9,
          questions: [{
            id: 4, prompt: "Preferred track", type: "single_choice", required: true,
            min_value: null, max_value: null, options: [{ id: 1, label: "Security" }],
          }],
        },
        published_at: "2026-01-01T00:00:00Z",
      },
    };
    return { data: { data: [], meta: { total_pages: 1 }, current_page: 1, last_page: 1 } };
  });

  open("/hr/historical-records/7");
  await screen.findByText("Application Questions (1)");
  fireEvent.click(screen.getByRole("button", { name: "View Questions" }));

  const dialog = within(await screen.findByRole("dialog"));
  expect(await dialog.findByText("Preferred track")).toBeTruthy();
  expect(dialog.getByText("Security")).toBeTruthy();
  fireEvent.click(dialog.getByRole("button", { name: "Copy all questions" }));

  expect(writeText).toHaveBeenCalledTimes(1);
  expect(JSON.parse(sessionStorage.getItem("syriatel-tms:copied-application-questions"))).toEqual([
    { type: "single_choice", prompt: "Preferred track", required: true, min_value: "", max_value: "", options: ["Security"] },
  ]);
  expect(api.get.mock.calls.every(([url]) => url.startsWith(base))).toBe(true);
});

it("combines historical employability with search and resets pagination when filtering", async () => {
  await i18n.changeLanguage("en");
  api.get.mockImplementation(async url => {
    if (url === base) return { data: overview };
    const params = new URLSearchParams(url.split("?")[1]);
    return { data: {
      current_page: Number(params.get("page")), last_page: 2,
      data: [true, false, null].map((answer, id) => ({
        id: id + 1, name: "Archive " + id, date: "2026-03-30T12:00:00Z", overall_rating: "4.00", score: "80", potential_for_hiring: answer,
      })),
    } };
  });
  open("/hr/historical-records/7?tab=evaluations");
  const table = within(await screen.findByRole("table"));
  expect(table.getByRole("columnheader", { name: "Employability" })).toBeTruthy();
  expect(table.getByText("Yes")).toBeTruthy();
  expect(table.getByText("No")).toBeTruthy();
  expect(within(table.getByRole("row", { name: /Archive 2/ })).getByText("—")).toBeTruthy();
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Archive" } });
  await waitFor(() => expect(api.get.mock.lastCall[0]).toContain("search=Archive"));
  fireEvent.click(await screen.findByRole("button", { name: "2" }));
  await waitFor(() => expect(api.get.mock.lastCall[0]).toContain("page=2"));
  fireEvent.click(screen.getByRole("button", { name: /filters/i }));
  const filter = screen.getByRole("combobox", { name: "Employability" });
  fireEvent.change(filter, { target: { value: "unspecified" } });
  await waitFor(() => expect(api.get.mock.lastCall[0]).toContain("employability=unspecified"));
  expect(api.get.mock.lastCall[0]).toContain(`${base}/evaluations?page=1`);
  expect(api.get.mock.lastCall[0]).toContain("search=Archive");
  fireEvent.click(await screen.findByRole("button", { name: "2" }));
  await waitFor(() => expect(api.get.mock.lastCall[0]).toContain("page=2"));
  expect(api.get.mock.lastCall[0]).toContain("employability=unspecified");
  fireEvent.change(filter, { target: { value: "" } });
  await waitFor(() => expect(api.get.mock.lastCall[0]).not.toContain("employability="));
});
