import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import i18n from "../../../../i18n";
import * as api from "../../../../Api/HrApi/matchingApi";
import ApplicantDetailsModal from "../ApplicantDetailsModal";

vi.mock("../../../../Api/HrApi/matchingApi");

const applicant = { id: 8, training_program_id: 3, full_name: "Maya", status: "pending" };
const rule = { rule: "required_majors", state: "needs_review", required: ["AI"], reason: "unresolved_major", case_id: 12, version: 0 };
const position = {
  title: "Networks", position_id: 14, score: 0.99, score_breakdown: { skills_semantic: 0.98 },
  explanation: { strongest_similarity: "skills_semantic", required_skills: [], preferred_skills: [] },
  rules: [rule], eligibility: "needs_review", recommended: false,
};
const result = { status: "completed", review: "current", program_name: "Spring", threshold: 0.45, positions: [position] };

function show(readOnly = false) {
  return render(<MemoryRouter><ApplicantDetailsModal applicant={applicant} readOnly={readOnly} onClose={vi.fn()} /></MemoryRouter>);
}

beforeEach(async () => { await i18n.changeLanguage("en"); });
afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

it.each(["en", "ar"])("shows the top three and keeps mandatory restrictions separate in %s", async (language) => {
  await i18n.changeLanguage(language);
  const t = (key) => i18n.t(`matching:${key}`);
  const eligible = [1, 2, 3, 4].map((id) => ({
    ...position, title: `Role ${id}`, position_id: id, score: 0.9 - id / 10, recommended: true, eligibility: "eligible", rules: [],
  }));
  api.getApplicantRecommendations.mockResolvedValue({ ...result, positions: [...eligible, position] });
  show();
  await screen.findByText("Role 3");
  expect(document.documentElement.dir).toBe(language === "ar" ? "rtl" : "ltr");
  expect(screen.getByText(t("recommendations.title"))).toBeTruthy();
  expect(screen.getAllByText(t("recommendations.breakdown"))).toHaveLength(3);
  expect(screen.queryByText("Role 4")).toBeNull();
  expect(screen.queryByText("Networks")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: i18n.t("matching:recommendations.all", { total: 5 }) }));
  expect(screen.getByText("Role 4")).toBeTruthy();
  expect(screen.getByText("Networks")).toBeTruthy();
  expect(screen.getByText(t("gate.needs_review"))).toBeTruthy();
  expect(screen.getAllByText(t("recommendations.requirements"))).toHaveLength(5);
  fireEvent.click(screen.getByText(t("recommendations.less")));
  expect(screen.queryByText("Networks")).toBeNull();
});

it("opens the existing evidence dialog and requires a reason, confirmation and refresh", async () => {
  const review = {
    id: 12, version: 0, application_id: 8, position_id: 14, fingerprint: "token", status: "open",
    rule: rule.rule, evidence_source: "metadata.major", review_reason: rule.reason,
  };
  api.getApplicantRecommendations.mockResolvedValueOnce(result).mockResolvedValue({ status: "stale" });
  api.getMatchingReview.mockResolvedValue({
    case: review, rules: [], history: [], pair_status: "unresolved",
    evidence: { position_title: "Networks", declared: "IT", required: ["AI"] },
  });
  api.decideMatchingReview.mockResolvedValue({ case: { version: 1 } });
  show();
  await screen.findByText(/No eligible position/);
  fireEvent.click(screen.getByText(/View all positions/));
  fireEvent.click(screen.getByText("Review eligibility"));
  const dialog = within(screen.getByRole("dialog", { name: i18n.t("matching:queue.inspect") }));
  expect((await dialog.findByRole("button", { name: "Approve" })).disabled).toBe(true);
  fireEvent.change(dialog.getByRole("textbox"), { target: { value: "Evidence verified" } });
  fireEvent.click(dialog.getByText("Approve"));
  expect(api.decideMatchingReview).not.toHaveBeenCalled();
  fireEvent.click(dialog.getByText("Confirm approval"));
  await screen.findByText(/Inputs changed/);
  expect(api.decideMatchingReview).toHaveBeenCalledWith(3, review, "approve", "Evidence verified");
  expect(screen.queryByText("Networks")).toBeNull();
});

it.each(["pending", "failed", "stale", "empty"])("distinguishes %s without old scores", async (status) => {
  api.getApplicantRecommendations.mockResolvedValue({ status });
  show();
  await waitFor(() => expect(api.getApplicantRecommendations).toHaveBeenCalledWith(3, 8, expect.any(AbortSignal)));
  expect(await screen.findByText(i18n.t(`matching:recommendations.${status}`))).toBeTruthy();
  expect(screen.queryByText("Review eligibility")).toBeNull();
});

it("does not fetch for read-only details or expose review actions for disabled programs", async () => {
  const view = show(true);
  expect(api.getApplicantRecommendations).not.toHaveBeenCalled();
  view.unmount();
  api.getApplicantRecommendations.mockResolvedValue({ ...result, review: "disabled" });
  show();
  fireEvent.click(await screen.findByText(/View all positions/));
  expect(screen.queryByText("Review eligibility")).toBeNull();
  expect(screen.queryByText("Assess eligibility")).toBeNull();
});

it("queues the existing formal assessment only on HR request", async () => {
  api.getApplicantRecommendations.mockResolvedValueOnce({ ...result, review: "required" })
    .mockResolvedValue({ ...result, review: "pending" });
  api.assessMatching.mockResolvedValue({ status: "queued" });
  show();
  const assess = await screen.findByText("Assess eligibility");
  expect(api.assessMatching).not.toHaveBeenCalled();
  fireEvent.click(assess);
  await screen.findByText(/Assessment queued/);
  expect(api.assessMatching).toHaveBeenCalledWith(3);
  expect(screen.queryByText("Review eligibility")).toBeNull();
});
