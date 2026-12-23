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
  await waitFor(() => expect(matching.getMatchingRun).toHaveBeenCalledWith(6, "91", 2, expect.anything(), {}));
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
  fireEvent.change(dialog.getByLabelText("Target majors"), { target: { value: "Custom degree" } });
  fireEvent.change(dialog.getByLabelText("Required majors"), { target: { value: "AI\nOther" } });
  fireEvent.change(dialog.getByLabelText("Minimum GPA (%)"), { target: { value: "70.5" } });
  fireEvent.click(dialog.getByLabelText("damascus"));
  fireEvent.click(dialog.getByLabelText("Requires full-time commitment"));
  fireEvent.click(dialog.getByRole("button", { name: "Save" }));

  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(matching.saveMatchingPosition).toHaveBeenCalledWith(5, undefined, expect.objectContaining({
    department_id: 3,
    title: "Cybersecurity",
    required_skills: ["Linux", "Python"],
    target_majors: ["Custom degree"],
    constraints: expect.objectContaining({ required_majors: ["AI", "Other"], allowed_cities: ["damascus"], min_gpa: 70.5, requires_full_time_commitment: true }),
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

it.each(["en", "ar"])("blocks allocation until persisted recommendations are ready in %s", async (language) => {
  await i18n.changeLanguage(language);
  matching.getMatchingRuns.mockResolvedValueOnce({
    ...overview, readiness: { ...overview.readiness, recommendation_block: "recommendations_pending" },
  });
  showPage();
  await screen.findByText(i18n.t("matching:errors.recommendations_pending"));
  const generate = screen.getByRole("button", { name: i18n.t("matching:generate") });
  expect(generate.disabled).toBe(true);
  fireEvent.click(generate);
  expect(matching.generatePlacements).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: i18n.t("matching:refresh") }));
  await waitFor(() => expect(generate.disabled).toBe(false));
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

const reviewPath = "/hr/applicants?tab=matching&program=5&section=reviews";
const review = {
  id: 1, applicant: "Example", application_id: 3, position_id: 82, position_title: "Data Operations",
  rule: "required_majors", status: "open", pair_status: "unresolved", version: 0, fingerprint: "f".repeat(64),
  evidence_source: "metadata.major", review_reason: "unresolved_major", last_suggestion: "Network Operations",
};
const page = {
  status: "completed", cases: [review],
  counts: { pairs: 2, eligible: 1, ineligible: 0, review_pairs: 1, affected_applicants: 1, unresolved: 1, open_rules: 1, approved: 0, declined: 0 },
  pagination: { total: 1, current_page: 1, last_page: 1 },
};
const evidence = {
  case: review, pair_status: "unresolved", rules: [], history: [],
  evidence: { declared: "Invented <b>degree</b>", required: ["AI"], position_title: review.position_title },
};

function showQueue() {
  matching.getMatchingRuns.mockResolvedValue({ ...overview, review_queue: true });
  showPage(reviewPath);
}

it("keeps a disabled cycle closed even with a review link", async () => {
  showPage(reviewPath);
  await screen.findByText(i18n.t("matching:queue.disabled"));
  expect(matching.searchMatchingReviews).not.toHaveBeenCalled();
});

it("separates timeout, malformed, filtered and genuinely empty responses", async () => {
  const noRows = { ...page, cases: [], pagination: { ...page.pagination, total: 0 } };
  matching.searchMatchingReviews.mockRejectedValueOnce(new Error("timeout")).mockResolvedValueOnce(noRows)
    .mockResolvedValueOnce(page).mockResolvedValueOnce(noRows).mockResolvedValueOnce({
      ...noRows, counts: { ...page.counts, eligible: 2, review_pairs: 0, affected_applicants: 0, unresolved: 0, open_rules: 0 },
    });
  showQueue();
  for (let i = 0; i < 2; i++) {
    await screen.findByText(/Could not verify the queue/);
    expect(screen.queryByText(/Assessment complete/)).toBeNull();
    await act(async () => fireEvent.click(screen.getByText("Try again")));
  }
  await screen.findByText("Network Operations", { selector: "bdi" });
  fireEvent.change(screen.getByLabelText("Rule status"), { target: { value: "approved" } });
  await screen.findByText(/No cases match/);
  expect(matching.searchMatchingReviews).toHaveBeenLastCalledWith(5, expect.objectContaining({ status: "approved", page: 1 }), expect.any(AbortSignal));
  fireEvent.click(screen.getByText("Reset"));
  await screen.findByText(/Assessment complete/);
  matching.assessMatching.mockRejectedValueOnce(new Error("offline"));
  fireEvent.click(screen.getByText("Assess eligibility"));
  await screen.findByText(/Could not confirm a new assessment/);
  expect(screen.queryByText(/Assessment complete/)).toBeNull();
});

it.each(["en", "ar"])("requires confirmation and fresh detail after a conflict in %s", async (language) => {
  await i18n.changeLanguage(language);
  const label = (key) => i18n.t(`matching:queue.${key}`);
  matching.searchMatchingReviews.mockResolvedValue(page);
  matching.getMatchingReview.mockResolvedValueOnce(evidence).mockResolvedValueOnce({
    ...evidence, case: { ...review, version: 1, status: "declined" }, pair_status: "declined",
    evidence: { ...evidence.evidence, declared: null },
  });
  matching.decideMatchingReview.mockRejectedValueOnce({ response: { status: 409 } });
  showQueue();
  fireEvent.click(await screen.findByText(label("inspect")));
  const dialog = within(screen.getByRole("dialog"));
  expect((await dialog.findByText(evidence.evidence.declared)).querySelector("b")).toBeNull();
  expect(dialog.getByText(label("reasons.unresolved_major"))).toBeTruthy();
  expect(dialog.getByRole("button", { name: label("approve") }).disabled).toBe(true);
  fireEvent.change(dialog.getByRole("textbox"), { target: { value: " Checked " } });
  fireEvent.click(dialog.getByText(label("approve")));
  expect(matching.decideMatchingReview).not.toHaveBeenCalled();
  fireEvent.click(dialog.getByText(label("confirm.approve")));
  await screen.findByText(label("conflict"));
  expect(matching.decideMatchingReview).toHaveBeenCalledWith(5, review, "approve", "Checked");
  fireEvent.click(await screen.findByText(label("inspect")));
  await screen.findByText(label("missing"));
  expect(screen.getByRole("textbox").value).toBe("");
  expect(screen.getByText(label("reopen"))).toBeTruthy();
  expect(screen.queryByText(label("approve"))).toBeNull();
  expect(matching.savePlacementLock).not.toHaveBeenCalled();
});

it("polls queued assessments and drops results from an earlier cycle", async () => {
  vi.useFakeTimers();
  let resolveOld;
  getProgramsApi.mockResolvedValue({ programs: [5, 7].map((id) => ({
    id, name: `Cycle ${id}`, lifecycle_phase: "registration_open",
  })) });
  matching.searchMatchingReviews.mockResolvedValueOnce({ status: "queued" })
    .mockImplementationOnce(() => new Promise((resolve) => { resolveOld = resolve; }))
    .mockRejectedValueOnce({ response: { data: { data: { reason: "review_stale" } } } });
  showQueue();
  await act(async () => {});
  expect(screen.getByText(/Assessment queued/)).toBeTruthy();
  await act(async () => vi.advanceTimersByTimeAsync(4000));
  await act(async () => fireEvent.change(screen.getByLabelText("Training cycle"), { target: { value: "7" } }));
  await act(async () => resolveOld(page));
  expect(screen.getByText(/Evidence changed/)).toBeTruthy();
  expect(screen.queryByRole("article")).toBeNull();
  expect(matching.searchMatchingReviews).toHaveBeenLastCalledWith(7, expect.any(Object), expect.any(AbortSignal));
});

const assessment = {
  status: "completed", policy_version: "shadow-v2", registry_version: "test-v1", snapshot_version: "a".repeat(64),
  affected_applicants: 0, unresolved: 0, open_rules: 0, block: null,
};

it.each(["en", "ar"])("blocks actionable pairs and links directly to the whole queue in %s", async (language) => {
  await i18n.changeLanguage(language);
  const pending = { ...assessment, affected_applicants: 1, unresolved: 2, open_rules: 3, block: "reviews_pending" };
  matching.getMatchingRuns.mockResolvedValue({
    ...overview, review_queue: true, readiness: { ...overview.readiness, assessment: pending },
  });
  matching.searchMatchingReviews.mockResolvedValue(page);
  showPage();
  const generate = await screen.findByRole("button", { name: i18n.t("matching:generate") });
  expect(generate.disabled).toBe(true);
  fireEvent.click(generate);
  expect(matching.generatePlacements).not.toHaveBeenCalled();
  expect(screen.getByText(i18n.t("matching:errors.reviews_pending"))).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: i18n.t("matching:gate.review") }));
  await screen.findByRole("button", { name: i18n.t("matching:queue.inspect") });
});

it.each([
  { status: "failed", block: "assessment_unavailable" },
  { status: "stale", block: "review_stale" },
  { status: "paused", block: "generation_paused" },
  { ...assessment, snapshot_version: null },
  { ...assessment, open_rules: 1 },
  { ...assessment, block: "lock_stale" },
])("rejects incomplete or blocked readiness $status $block", async (state) => {
  matching.getMatchingRuns.mockResolvedValue({
    ...overview, review_queue: true, readiness: { ...overview.readiness, assessment: state },
  });
  showPage();
  expect((await screen.findByRole("button", { name: "Generate placements" })).disabled).toBe(true);
  expect(screen.getByText(i18n.t("matching:errors." + (state.block || "assessment_failed")))).toBeTruthy();
});

it.each(["en", "ar"])("keeps historical exception evidence separate from live locks and warnings in %s", async (language) => {
  await i18n.changeLanguage(language);
  matching.getMatchingRuns.mockResolvedValue({
    ...overview, review_queue: true, readiness: { ...overview.readiness, assessment }, runs: [completed],
  });
  matching.getMatchingRun.mockResolvedValue({
    ...completed, scoring_configuration: { min_match_threshold: 0.45 },
    review_snapshot: { ...assessment, locks: [{ application_id: 106, actor: 7, confirmed_at: date, reason: "Test exception", score: 0.65 }] },
    results: [{ ...completed.results[0], review_reasons: ["near_tie"], is_locked: true,
      explanation: { supporting_evidence: ["required_majors"], missing_requirements: ["min_gpa"] },
      eligibility: { 81: { state: "ineligible", rules: [
        { rule: "min_gpa", state: "ineligible", evidence_source: "metadata.gpa", declared: 65, required: 80 },
        { rule: "required_majors", state: "eligible", evidence_source: "metadata.major", declared: "AI", required: ["Artificial Intelligence"] },
      ] } },
    }],
  });
  showPage();
  const detail = await screen.findByRole("button", { name: i18n.t("matching:detail.openFor", { applicant: "Sara" }) });
  expect(screen.getByRole("button", { name: i18n.t("matching:generate") }).disabled).toBe(false);
  fireEvent.click(detail);
  const dialog = within(screen.getByRole("dialog"));
  for (const text of ["Test exception", "AI", "Artificial Intelligence", i18n.t("matching:gate.near_tie")]) {
    expect(dialog.getByText(text)).toBeTruthy();
  }
  expect(dialog.queryByText("min_gpa")).toBeNull();
});

const semanticDetail = { ...evidence, suggestions_enabled: true, registry_version: "test-v1" };
const suggestion = {
  version: review.version, fingerprint: review.fingerprint, registry_version: "test-v1",
  model: "BAAI/bge-m3", model_revision: "a".repeat(40), preprocessing: "qualification-v1",
  groups: [{ index: 0, term: "Intelligent Systems Engineering", concepts: [
    { id: "major.ai", en: "Artificial Intelligence", ar: "الذكاء الاصطناعي", revision: 1 },
  ] }],
};

it.each(["en", "ar"])("keeps semantic suggestions separate from proof and decisions in %s", async (language) => {
  await i18n.changeLanguage(language);
  const label = (key) => i18n.t(`matching:${key}`);
  matching.searchMatchingReviews.mockResolvedValue(page);
  matching.getMatchingReview.mockResolvedValue(semanticDetail);
  matching.getMatchingSuggestions.mockResolvedValue(suggestion);
  showQueue();
  fireEvent.click(await screen.findByText(label("queue.inspect")));
  const dialog = within(screen.getByRole("dialog"));
  const term = suggestion.groups[0].concepts[0][language];
  await dialog.findByText(term);
  expect(dialog.getByText(label("semantic.title"))).toBeTruthy();
  expect(dialog.getByText(label("semantic.hint"))).toBeTruthy();
  expect(dialog.getByText(/BAAI\/bge-m3/)).toBeTruthy();
  fireEvent.click(dialog.getByText(label("semantic.none")));
  expect(dialog.queryByText(term)).toBeNull();
  expect(dialog.getByRole("textbox").value).toBe("");
  expect(dialog.getByRole("button", { name: label("queue.approve") }).disabled).toBe(true);
  expect(matching.decideMatchingReview).not.toHaveBeenCalled();
  fireEvent.click(dialog.getByText(label("semantic.restore")));
  expect(dialog.getByText(term)).toBeTruthy();
});

it("rejects stale hints and lets HR finish through retry, outage and empty results", async () => {
  matching.searchMatchingReviews.mockResolvedValue(page);
  matching.getMatchingReview.mockResolvedValue(semanticDetail);
  matching.getMatchingSuggestions.mockResolvedValueOnce({ ...suggestion, version: 9 })
    .mockRejectedValueOnce(new Error("offline")).mockResolvedValueOnce({ ...suggestion, groups: [] });
  matching.decideMatchingReview.mockResolvedValue({ case: { version: 1 } });
  showQueue();
  fireEvent.click(await screen.findByText("Review evidence"));
  const dialog = within(screen.getByRole("dialog"));
  await dialog.findByText(/Suggestions are unavailable/);
  expect(dialog.queryByText("Artificial Intelligence")).toBeNull();
  fireEvent.change(dialog.getByRole("textbox"), { target: { value: "Evidence checked" } });
  fireEvent.click(dialog.getByText("Try again"));
  await waitFor(() => expect(matching.getMatchingSuggestions).toHaveBeenCalledTimes(2));
  expect(dialog.getByRole("button", { name: "Approve" }).disabled).toBe(false);
  fireEvent.click(dialog.getByText("Try again"));
  await dialog.findByText(/No suggestions for this rule/);
  fireEvent.click(dialog.getByText("Approve"));
  fireEvent.click(dialog.getByText(i18n.t("matching:queue.confirm.approve")));
  expect(matching.decideMatchingReview).toHaveBeenCalledWith(5, review, "approve", "Evidence checked");
});

const catalog = {
  registry_version: "test-v1", history: [], pending: [], exceptions: [],
  concepts: [
    { id: "major.ai", en: "Artificial Intelligence", ar: "الذكاء الاصطناعي", status: "approved", domain: "major", aliases: ["AI"] },
    { id: "skill.python", en: "Python", ar: "بايثون", status: "approved", domain: "skill", aliases: [] },
  ],
};

it.each(["en", "ar"])("keeps an equivalent proposal separate from a local decision in %s", async (language) => {
  await i18n.changeLanguage(language);
  const label = (key) => i18n.t(`matching:terms.${key}`);
  matching.getMatchingTerminology.mockResolvedValue(catalog);
  matching.searchMatchingReviews.mockResolvedValue(page);
  matching.getMatchingReview.mockResolvedValue(evidence);
  matching.changeMatchingTerminology.mockResolvedValue({ id: 1 });
  showQueue();
  fireEvent.click(await screen.findByText(i18n.t("matching:queue.inspect")));
  const dialog = within(screen.getByRole("dialog"));
  fireEvent.click(await dialog.findByText(label("fromCase")));
  expect(dialog.queryByText(/Python/)).toBeNull();
  const fill = (key, value) => fireEvent.change(dialog.getByLabelText(label(key)), { target: { value } });
  fill("search", "الذكاء");
  fill("concept", "major.ai");
  fill("label", "Novel Intelligence");
  fill("translation", "ذكاء تجريبي");
  fill("reason", "Synthetic");
  fireEvent.click(dialog.getByText(label("propose")));
  await waitFor(() => expect(matching.changeMatchingTerminology).toHaveBeenCalledWith(5, {
    action: "alias", case_id: 1, version: 0, fingerprint: review.fingerprint, base: "test-v1",
    concept: "major.ai", aliases: ["Novel Intelligence", "ذكاء تجريبي"], reason: "Synthetic",
  }));
  expect(matching.decideMatchingReview).not.toHaveBeenCalled();
  expect(matching.savePlacementLock).not.toHaveBeenCalled();
});

it("requires the current impact preview and a second publisher, then clears stale confirmation", async () => {
  const proposal = { id: 2, revision: "abc", proposed_by: 4, action: "alias", concepts: catalog.concepts };
  matching.getMatchingTerminology.mockResolvedValue({ ...catalog, pending: [proposal, { ...proposal, id: 3, can_publish: true }] });
  matching.searchMatchingReviews.mockResolvedValue(page);
  matching.changeMatchingTerminology.mockResolvedValueOnce({
    confirmation: "current", affected: 1, evaluated: 2, added: 0, removed: 1, collisions: 0, changes: [],
  }).mockRejectedValueOnce({ response: { status: 409, data: { data: { reason: "review_stale" } } } });
  showQueue();
  fireEvent.click(await screen.findByText("Manage matching terminology"));
  expect(await screen.findByText(/A different reviewer/)).toBeTruthy();
  expect(screen.queryByText(/Approve and publish/)).toBeNull();
  fireEvent.click(screen.getByText("Preview impact"));
  await screen.findByText(/1 of 2 applications/);
  fireEvent.click(screen.getByText(/Approve and publish/));
  await screen.findByText(i18n.t("matching:errors.review_stale"));
  expect(matching.changeMatchingTerminology).toHaveBeenLastCalledWith(5, { action: "publish", proposal: 3, confirmation: "current" });
  expect(screen.queryByText(/Approve and publish/)).toBeNull();
});

it("adds only the selected domain and keeps exact custom position labels local", async () => {
  matching.getMatchingRuns.mockResolvedValue({ ...overview, review_queue: true });
  matching.getMatchingTerminology.mockResolvedValue(catalog);
  showPage("/hr/placements?program=5&section=positions");
  const add = await screen.findByRole("button", { name: "Add position" });
  await waitFor(() => expect(add.disabled).toBe(false));
  fireEvent.click(add);
  const dialog = within(screen.getByRole("dialog"));
  fireEvent.change(dialog.getByLabelText("Required majors"), { target: { value: "Custom C++" } });
  const pick = await dialog.findByLabelText("Approved concept");
  expect(pick.textContent).not.toContain("Python");
  fireEvent.change(pick, { target: { value: "major.ai" } });
  fireEvent.click(dialog.getByText("Add label"));
  expect(dialog.getByLabelText("Required majors").value).toBe("Custom C++\nArtificial Intelligence");
  fireEvent.change(dialog.getByLabelText("Add to field"), { target: { value: "must_have_keywords" } });
  expect(pick.textContent).toContain("Python");
  expect(matching.changeMatchingTerminology).not.toHaveBeenCalled();
});

it.each(["en", "ar"])("filters and pages automatic positions in %s", async (language) => {
  await i18n.changeLanguage(language);
  const title = (key) => i18n.t("matching:catalog." + key);
  getDepartmentsApi.mockResolvedValue({ data: [{ id: 3, name: "Technology" }, { id: 4, name: "Operations" }] });
  matching.getMatchingPositions.mockResolvedValue(Array.from({ length: 55 }, (_, id) => ({
    ...positions[0], id, title: "Role " + id, enabled: id !== 0, department_id: id === 1 ? 4 : 3,
  })));
  showPage();
  fireEvent.click(await screen.findByRole("tab", { name: title("program") }));
  expect(screen.getAllByRole("tab")).toHaveLength(2);
  expect(screen.getByRole("tab", { name: title("allocation") })).toBeTruthy();
  await screen.findByText("Role 54");
  expect(screen.queryByText("Role 0")).toBeNull();
  fireEvent.click(screen.getByText("2", { selector: "button" }));
  expect(screen.getByText("Role 44")).toBeTruthy();
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "role 1" } });
  expect(screen.getByText("Role 19")).toBeTruthy();
  const department = screen.getByLabelText(i18n.t("matching:positions.department"));
  fireEvent.change(department, { target: { value: "4" } });
  expect(screen.getByText("Role 1")).toBeTruthy();
  expect(screen.queryByText("Role 11")).toBeNull();
  fireEvent.change(screen.getByLabelText(title("status")), { target: { value: "disabled" } });
  expect(screen.getByText(title("noResults"))).toBeTruthy();
  fireEvent.change(department, { target: { value: "" } });
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "" } });
  expect(screen.getByText("Role 0")).toBeTruthy();
  expect(screen.getByRole("button", { name: title("enable") })).toBeTruthy();
});

it("previews local overrides before explicit sync and disables without deleting the snapshot", async () => {
  matching.getMatchingPositions.mockResolvedValue([{ ...positions[0], position_definition_id: 1,
    revision: 7, definition_revision: 3, definition: { revision: 4 }, inherited_min_seats: 1, inherited_max_seats: 5 }]);
  matching.previewPosition.mockResolvedValue({ revision: 4, confirmation: "preview",
    changes: { max_seats: { before: 2, after: 5 }, required_majors: { before: [], after: ["Networks"] } } });
  showPage("/hr/applicants?tab=matching&program=5&section=positions");
  fireEvent.click(await screen.findByRole("button", { name: "Compare with department position" }));
  const dialog = within(screen.getByRole("dialog"));
  await dialog.findByText("Networks");
  expect(dialog.getByText("Maximum seats")).toBeTruthy();
  expect(matching.syncPosition).not.toHaveBeenCalled();
  fireEvent.click(dialog.getByRole("button", { name: "Confirm synchronization" }));
  await waitFor(() => expect(matching.syncPosition).toHaveBeenCalledWith(5, 81, "preview", "en"));
  await waitFor(() => expect(screen.getByRole("button", { name: "Disable position" }).disabled).toBe(false));
  fireEvent.click(screen.getByRole("button", { name: "Disable position" }));
  expect(matching.saveMatchingPosition).toHaveBeenCalledWith(5, 81, { enabled: false, expected_revision: 7 }, "en");
  expect(screen.queryByRole("button", { name: "Remove position" })).toBeNull();
});

it("keeps historical positions read only and hides the catalog importer", async () => {
  showPage("/hr/applicants?tab=matching&program=6&section=positions");
  await screen.findByText("Network Operations");
  expect(screen.queryByRole("button", { name: "Add from departments" })).toBeNull();
  expect(screen.queryByRole("button", { name: "Disable position" })).toBeNull();
  expect(screen.getAllByRole("button", { name: "View position" })).toHaveLength(2);
});

it.each(["en", "ar"])("ranks suitable applicants and links directly to HR details in %s", async (language) => {
  await i18n.changeLanguage(language);
  const number = new Intl.NumberFormat(language);
  const label = (title) => i18n.t("matching:ranking.open", { title });
  matching.getMatchingPositions.mockResolvedValue([
    { ...positions[0], definition: { revision: 3 }, definition_revision: 2, reserved_seats: 1, locked_seats: 1 },
    { ...positions[1], enabled: false },
  ]);
  matching.getPositionApplicants.mockResolvedValue({
    incomplete: 1, needs_review: 2, threshold: 0.45,
    applicants: [{ application_id: 106, name: "Sara", eligibility: "eligible", score: 0.75,
      score_breakdown: { required_skills_lexical: 0.5, skills_semantic: 0.85 },
      explanation: { strongest_similarity: "skills_semantic", required_skills: ["Linux", "SQL"], missing_required: ["Linux"] } }],
  });
  showPage("/hr/applicants?tab=matching&program=5&section=positions");
  fireEvent.click(await screen.findByRole("button", { name: label(positions[0].title) }));
  expect(screen.getAllByRole("tab")).toHaveLength(2);
  expect(screen.queryByRole("button", { name: label(positions[1].title) })).toBeNull();
  expect(screen.getByText(i18n.t("matching:ranking.seats", { reserved: number.format(1), remaining: number.format(0) }))).toBeTruthy();
  expect(screen.getByText(i18n.t("matching:ranking.sync"))).toBeTruthy();
  const dialog = within(screen.getByRole("dialog"));
  expect((await dialog.findByRole("link", { name: "Sara" })).getAttribute("href")).toBe("/hr/applicants?tab=list&record=106");
  expect(matching.getPositionApplicants).toHaveBeenCalledWith(5, 81, expect.any(AbortSignal));
  expect(dialog.getByText(i18n.t("matching:ranking.incomplete", { total: number.format(1) }))).toBeTruthy();
  expect(dialog.getByText(new Intl.NumberFormat(language, { style: "percent" }).format(0.75))).toBeTruthy();
  expect(dialog.getByText(i18n.t("matching:gate.eligible"))).toBeTruthy();
  expect(dialog.getByText("Linux")).toBeTruthy();
  const summary = dialog.getByText(i18n.t("matching:recommendations.breakdown"));
  fireEvent.click(summary);
  expect(summary.closest("details").open).toBe(true);
  fireEvent.keyDown(summary, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
});

it.each(["en", "ar"])("reserves the empty ranking for complete results in %s", async (language) => {
  await i18n.changeLanguage(language);
  const empty = { applicants: [], incomplete: 0, needs_review: 0 };
  matching.getPositionApplicants
    .mockResolvedValueOnce({ ...empty, incomplete: 3, issues: { failed: 1, pending: 1, stale: 1 } })
    .mockResolvedValueOnce({ ...empty, needs_review: 1 })
    .mockResolvedValueOnce(empty);
  showPage("/hr/applicants?tab=matching&program=5&section=positions");
  fireEvent.click(await screen.findByRole("button", {
    name: i18n.t("matching:ranking.open", { title: positions[0].title }),
  }));
  const dialog = within(screen.getByRole("dialog"));
  const none = i18n.t("matching:ranking.none");
  const refresh = dialog.getByRole("button", { name: i18n.t("matching:refresh") });
  expect(document.documentElement.dir).toBe(language === "ar" ? "rtl" : "ltr");
  const count = new Intl.NumberFormat(language).format(1);
  for (const status of ["failed", "pending", "stale"]) {
    await dialog.findByText(`${i18n.t("matching:recommendations." + status)} (${count})`);
  }
  expect(dialog.queryByText(none)).toBeNull();
  fireEvent.click(refresh);
  await dialog.findByText(i18n.t("matching:ranking.review", { total: new Intl.NumberFormat(language).format(1) }));
  expect(dialog.queryByText(none)).toBeNull();
  fireEvent.click(refresh);
  await dialog.findByText(none);
});

it.each([["en", "capacity"], ["ar", "capacity"], ["en", "locked"], ["ar", "global"]])(
  "explains a different individual best and stale history in %s for %s", async (language, reason) => {
    await i18n.changeLanguage(language);
    matching.getMatchingRuns.mockResolvedValue({ ...overview, runs: [completed] });
    matching.getMatchingRun.mockResolvedValue({ ...completed, stale: true, results: [{ ...completed.results[0],
      explanation: { individual_best: { title: "Data Operations", score: 0.92, reason } },
    }] });
    showPage();
    fireEvent.click(await screen.findByRole("button", { name: i18n.t("matching:detail.openFor", { applicant: "Sara" }) }));
    expect(screen.getByText(i18n.t("matching:ranking.stale"))).toBeTruthy();
    const dialog = within(screen.getByRole("dialog"));
    expect(dialog.getByText(new Intl.NumberFormat(language, { style: "percent" }).format(0.92))).toBeTruthy();
    expect(dialog.getByText(i18n.t("matching:ranking." + reason))).toBeTruthy();
  });
