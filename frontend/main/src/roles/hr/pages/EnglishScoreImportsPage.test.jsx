import { afterEach, beforeEach, expect, it } from "vitest";
import { cleanup, render, screen } from "@testing-library/react";
import i18n from "../../../i18n";
import tones from "../../../components/ui/Badge.module.css";
import { BatchSummary } from "./EnglishScoreImportsPage";

beforeEach(async () => { await i18n.changeLanguage("en"); });
afterEach(cleanup);

function summary(counts, exceptions = 0) {
  return {
    counts, exception_rows: exceptions, total_rows: 2, matched_rows: 2, fully_matched: true,
    applicant_count: 2, applicants_without_scores: 2 - (counts.applied ?? 0),
  };
}

it.each([
  ["valid", 2, "blue", "green"],
  ["partially invalid", 1, "amber", "amber"],
  ["all invalid", 0, "red", "red"],
])("distinguishes matches, valid scores and writes for %s rows", (_, valid, previewTone, reportTone) => {
  const invalid = 2 - valid;
  const batch = (status) => summary({
    ...(valid && { [status]: valid }),
    ...(invalid && { out_of_range: invalid }),
  }, invalid);
  const { rerender } = render(<BatchSummary summary={batch("ready")} />);
  expect(screen.getByText("Email matches at preview · 2 of 2")).toBeTruthy();
  expect(screen.getByText(`Matched rows with valid scores at preview · ${valid} of 2`)).toBeTruthy();
  expect(screen.getByText(`Ready to apply · ${valid} of 2`).classList).toContain(tones[previewTone]);
  expect(screen.queryByText(/100%|Scores applied/)).toBeNull();

  rerender(<BatchSummary confirmed summary={batch("applied")} />);
  expect(screen.getByText(`Scores applied · ${valid} of 2`).classList).toContain(tones[reportTone]);
  expect(screen.getByText(`Rows needing attention · ${invalid}`)).toBeTruthy();
  expect(screen.queryByText(/100%/)).toBeNull();
});

it("counts replacements only when approved and never counts unchanged scores as writes", () => {
  const preview = summary({ replacement: 1, unchanged: 1 });
  const { rerender } = render(<BatchSummary summary={preview} />);
  expect(screen.getByText("Ready to apply · 0 of 2")).toBeTruthy();
  rerender(<BatchSummary summary={preview} replaceExisting />);
  expect(screen.getByText("Ready to apply · 1 of 2")).toBeTruthy();
  rerender(<BatchSummary confirmed summary={summary({ replacement_skipped: 1, unchanged: 1 }, 1)} />);
  expect(screen.getByText("Scores applied · 0 of 2").classList).toContain(tones.amber);
});

it("keeps stale scores separate from applied scores in Arabic", async () => {
  await i18n.changeLanguage("ar");
  render(<BatchSummary confirmed summary={summary({ applied: 1, stale: 1 }, 1)} />);
  expect(screen.getByText("الدرجات المحفوظة · 1 من 2").classList).toContain(tones.amber);
  expect(screen.queryByText(/100%/)).toBeNull();
});
