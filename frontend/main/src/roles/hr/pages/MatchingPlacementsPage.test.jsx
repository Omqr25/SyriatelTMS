import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, useLocation } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import i18n from "../../../i18n";
import * as matching from "../../../Api/HrApi/matchingApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import { getDepartmentsApi } from "../../../Api/HrApi/departmentsApi";
import MatchingPlacementsPage from "./MatchingPlacementsPage";

vi.mock("../../../Api/HrApi/matchingApi");
vi.mock("../../../Api/HrApi/registrationApi");
vi.mock("../../../Api/HrApi/departmentsApi");

const date = "2026-11-30T12:00:00Z";
const positions = [
  { id: 81, title: "Network Operations", department_id: 3, min_seats: 1, max_seats: 2, embedding_status: "completed" },
  { id: 82, title: "Data Operations", department_id: 3, min_seats: 0, max_seats: 1, embedding_status: "completed" },
];
const overview = {
  enabled: true,
  readiness: {
    applications: { completed: 1, pending: 0, needs_ocr: 0, failed: 0, without_cv: 0 },
    positions: { total: 2, ready: 2, pending: 0, failed: 0 },
  },
  runs: [],
  locks: [],
  active_run_id: null,
};
const queued = { id: 91, status: "queued", created_at: date };
const completed = {
  ...queued,
  status: "completed",
  model_version: "BAAI/bge-m3",
  weights_version: "v1",
  solver_status: "OPTIMAL",
  finished_at: date,
  counts: { applications: 1, assigned: 1, unassigned: 0, needs_review: 1 },
  unfilled_positions: [{ position_id: 83, position_title: "Support", min_seats: 1, max_seats: 2, assigned_count: 0, deficit: 1 }],
  results_pagination: { current_page: 1, last_page: 2, per_page: 50, total: 51 },
  results: [
    {
      application_id: 106,
      application_name: "Sara",
      position_id: 81,
      position_title: "Network Operations",
      score: 0.65,
      score_breakdown: { skills_semantic: 0.75 },
      alternatives: [{ position_id: 82, position_title: "Data Operations", score: 0.64 }],
      explanation: { supporting_evidence: ["Network troubleshooting"], missing_requirements: ["Linux certification"], uncertainty: "The alternatives scored closely." },
      uncertainty_flag: true,
      is_locked: false,
    },
  ],
};

function Location() {
  return <output aria-label="Page URL">{useLocation().search}</output>;
}

function showPage(path = "/hr/placements") {
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Location />
      <MatchingPlacementsPage />
    </MemoryRouter>,
  );
}

beforeEach(async () => {
  await i18n.changeLanguage("en");
  getProgramsApi.mockResolvedValue({ programs: [{ id: 5, name: "November cycle", lifecycle_phase: "registration_closed", has_applicants: true }, { id: 6, name: "Earlier cycle", archived_at: date }] });
  getDepartmentsApi.mockResolvedValue({ data: [{ id: 3, name: "Technology" }] });
  matching.getMatchingRuns.mockResolvedValue(overview);
  matching.getMatchingPositions.mockResolvedValue(positions);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.resetAllMocks();
});

it("queues a run and polls its results, then locks an alternate position for the next run", async () => {
  vi.useFakeTimers();
  matching.generatePlacements.mockImplementation(async () => {
    matching.getMatchingRuns.mockResolvedValue({ ...overview, active_run_id: 91, runs: [queued] });
    return queued;
  });
  matching.getMatchingRun.mockResolvedValueOnce(queued).mockImplementation(async () => {
    matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [completed] });
    return completed;
  });
  matching.savePlacementLock.mockImplementation(async () => {
    matching.getMatchingRuns.mockResolvedValue({
      ...overview, runs: [completed], locks: [{ application_id: 106, application_name: "Sara", position_id: 82, position_title: "Data Operations" }],
    });
  });
  matching.removePlacementLock.mockImplementation(async () => {
    matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [completed] });
  });
  showPage();
  await act(async () => {});

  await act(async () => fireEvent.click(screen.getByRole("button", { name: "Generate placements" })));
  expect(matching.generatePlacements).toHaveBeenCalledWith(5, "en");
  expect(screen.getByLabelText("Page URL").textContent).toBe("?program=5&run=91");
  expect(screen.getByText("The results will appear here when this run finishes.")).toBeTruthy();

  await act(async () => vi.advanceTimersByTimeAsync(8000));
  expect(screen.getByText("Unfilled minimum seats")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "View placement details for Sara" }));
  const dialog = screen.getByRole("dialog");
  expect(within(dialog).getByText("Network troubleshooting")).toBeTruthy();
  expect(within(dialog).getByText("Linux certification")).toBeTruthy();
  fireEvent.change(within(dialog).getByLabelText("Position to lock for future runs"), { target: { value: "82" } });
  await act(async () => fireEvent.click(within(dialog).getByRole("button", { name: "Lock placement" })));
  expect(matching.savePlacementLock).toHaveBeenCalledWith(5, 106, 82, "en", undefined);
  await act(async () => fireEvent.click(screen.getByRole("button", { name: "Remove lock" })));
  expect(matching.removePlacementLock).toHaveBeenCalledWith(5, 106, "en");
  expect(screen.queryByRole("button", { name: "Remove lock" })).toBeNull();
  expect(screen.getByRole("button", { name: "View placement details for Sara" })).toBeTruthy();
});

it("loads an eligible program automatically and switches program-scoped reads", async () => {
  getProgramsApi.mockResolvedValue({ programs: [
    { id: 8, name: "Future", lifecycle_phase: "upcoming" },
    { id: 5, name: "Closed registration", lifecycle_phase: "registration_closed", has_applicants: true },
    { id: 7, name: "In training", lifecycle_phase: "in_progress" },
  ] });
  showPage();
  const programs = await screen.findByRole("combobox", { name: "Training cycle" });
  expect(programs.value).toBe("5");
  expect(within(programs).queryByRole("option", { name: "Future" })).toBeNull();
  fireEvent.change(programs, { target: { value: "7" } });
  await waitFor(() => expect(matching.getMatchingRuns).toHaveBeenLastCalledWith(7, expect.any(AbortSignal)));
});

it("opens an archived run deep link and requests the next results page", async () => {
  matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [completed] });
  matching.getMatchingRun.mockResolvedValue(completed);
  showPage("/hr/placements?program=6&run=91");

  await screen.findByText("Sara");
  expect(screen.getByRole("combobox", { name: "Training cycle" }).value).toBe("6");
  expect(screen.getByRole("button", { name: "Generate placements" }).disabled).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  await waitFor(() => expect(matching.getMatchingRun).toHaveBeenCalledWith(6, "91", 2, expect.anything()));
  fireEvent.click(screen.getByRole("button", { name: "View placement details for Sara" }));
  expect(screen.queryByRole("button", { name: "Lock placement" })).toBeNull();
});

it("keeps position setup available with matching disabled and sends typed eligibility rules", async () => {
  matching.getMatchingRuns.mockResolvedValue({ ...overview, enabled: false });
  matching.saveMatchingPosition.mockResolvedValue({ id: 83 });
  showPage("/hr/applicants?tab=matching&program=5&section=positions");

  const add = await screen.findByRole("button", { name: "Add position" });
  await waitFor(() => expect(add.disabled).toBe(false));
  expect(screen.getByText("Placement generation is unavailable until the matching service is configured.")).toBeTruthy();
  fireEvent.click(add);
  const dialog = within(screen.getByRole("dialog"));
  fireEvent.change(dialog.getByLabelText("Position title"), { target: { value: "Cybersecurity" } });
  fireEvent.change(dialog.getByLabelText("Department"), { target: { value: "3" } });
  fireEvent.change(dialog.getByLabelText("Required skills"), { target: { value: "Linux\nPython\nLinux" } });
  fireEvent.change(dialog.getByLabelText("Minimum GPA (%)"), { target: { value: "70.5" } });
  fireEvent.click(dialog.getByLabelText("damascus"));
  fireEvent.click(dialog.getByLabelText("Requires full-time commitment"));
  fireEvent.click(dialog.getByRole("button", { name: "Save" }));

  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(matching.saveMatchingPosition).toHaveBeenCalledWith(5, undefined, expect.objectContaining({
    department_id: 3,
    title: "Cybersecurity",
    required_skills: ["Linux", "Python"],
    constraints: expect.objectContaining({ allowed_cities: ["damascus"], min_gpa: 70.5, requires_full_time_commitment: true }),
  }), "en");
});

it("blocks generation while a CV is pending, even with other completed CVs", async () => {
  matching.getMatchingRuns.mockResolvedValue({
    ...overview,
    readiness: { ...overview.readiness, applications: { ...overview.readiness.applications, pending: 1 } },
  });
  showPage();
  await screen.findByText(/Wait for all pending CVs/);
  const generate = screen.getByRole("button", { name: "Generate placements" });
  expect(generate.disabled).toBe(true);
  fireEvent.click(generate);
  expect(matching.generatePlacements).not.toHaveBeenCalled();
});

it("requires a reason for the checked position and clears the warning on selection changes", async () => {
  matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [completed] });
  matching.getMatchingRun.mockResolvedValue(completed);
  const conflict = { response: { status: 409, data: { data: {
    reason: "override_required", failed_rules: ["min_gpa"], score: 0.44999, threshold: 0.45, confirmation: "token",
  } } } };
  matching.savePlacementLock.mockRejectedValueOnce(conflict).mockRejectedValueOnce(conflict).mockResolvedValueOnce({});
  showPage("/hr/placements?program=5&run=91");
  fireEvent.click(await screen.findByRole("button", { name: "View placement details for Sara" }));
  const dialog = within(screen.getByRole("dialog"));
  fireEvent.click(dialog.getByRole("button", { name: "Lock placement" }));
  expect((await dialog.findByRole("alert")).textContent).toContain("Minimum GPA");
  expect(dialog.getByRole("alert").textContent).toContain("44.99% is below the minimum of 45%");
  expect(dialog.getByRole("button", { name: "Confirm override and lock" }).disabled).toBe(true);
  fireEvent.change(dialog.getByLabelText("Reason for override"), { target: { value: "First reason" } });
  fireEvent.change(dialog.getByLabelText("Position to lock for future runs"), { target: { value: "82" } });
  expect(dialog.queryByRole("alert")).toBeNull();
  fireEvent.click(dialog.getByRole("button", { name: "Lock placement" }));
  const reason = await dialog.findByLabelText("Reason for override");
  expect(reason.value).toBe("");
  fireEvent.change(reason, { target: { value: "Approved by HR" } });
  await act(async () => fireEvent.click(dialog.getByRole("button", { name: "Confirm override and lock" })));
  expect(matching.savePlacementLock).toHaveBeenLastCalledWith(5, 106, 82, "en", {
    confirmation: "token", override_reason: "Approved by HR",
  });
});

it.each([
  ["en", "Eligibility rules exclude all positions"],
  ["ar", "لا يستوفي شروط أي شاغر"],
])("shows the current major exclusion and original service evidence in %s", async (language, heading) => {
  await i18n.changeLanguage(language);
  const reason = "Candidate major 'AI' does not match required majors: Artificial Intelligence.";
  const run = {
    ...completed,
    counts: { applications: 1, assigned: 0, unassigned: 1, needs_review: 0 },
    results: [{
      application_id: 106, application_name: "Sample", position_id: null,
      unassigned_reason: "all_ineligible", disqualification_summary: { 81: [reason] },
    }],
  };
  matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [run] });
  matching.getMatchingRun.mockResolvedValue(run);
  showPage("/hr/placements?program=5&run=91");
  fireEvent.click(await screen.findByRole("button", { name: /Sample/ }));
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getByText(heading)).toBeTruthy();
  const close = dialog.getByRole("button");
  const summary = dialog.getByText(i18n.t("matching:detail.eligibilityChecks"));
  expect(document.activeElement).toBe(close);
  expect(fireEvent.keyDown(close, { key: "Tab" })).toBe(true);
  fireEvent.keyDown(close, { key: "Tab", shiftKey: true });
  expect(document.activeElement).toBe(summary);
  fireEvent.keyDown(summary, { key: "Tab" });
  expect(document.activeElement).toBe(close);
  fireEvent.click(summary);
  expect(dialog.getByText(reason).closest("details").open).toBe(true);
});

it("shows a failed overview and retries without claiming an empty run history", async () => {
  matching.getMatchingRuns.mockRejectedValueOnce(new Error("offline"));
  showPage();
  const error = await screen.findByRole("alert");
  expect(screen.queryByText(i18n.t("matching:noRuns"))).toBeNull();
  fireEvent.click(within(error).getByRole("button", { name: "Try again" }));
  await screen.findByText(i18n.t("matching:noRuns"));
  expect(matching.getMatchingRuns).toHaveBeenCalledTimes(2);
});
