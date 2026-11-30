import React from "react";
import { render, screen, cleanup } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import EvaluationDetailsModal from "./EvaluationDetailsModal";

vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));
vi.mock("../../../components/ui/Modal", () => ({ default: ({ children }) => <div>{children}</div> }));
afterEach(cleanup);

it("preserves the original date and shows the accepted reevaluation date separately", () => {
  render(<EvaluationDetailsModal evaluation={{
    evaluation_date: "10-01-2030 10:00", reevaluation_date: "12-01-2030 14:30", indicators: [],
  }} onClose={() => {}} />);
  expect(screen.getByText("evaluation.originalDate:")).toBeTruthy();
  expect(screen.getByText("10/01/2030 10:00")).toBeTruthy();
  expect(screen.getByText("evaluation.reevaluationDate:")).toBeTruthy();
  expect(screen.getByText("12/01/2030 14:30")).toBeTruthy();
});

it.each([null, undefined])("does not show a reevaluation date when it is %s", (date) => {
  render(<EvaluationDetailsModal evaluation={{
    evaluation_date: "10-01-2030 10:00", reevaluation_date: date, indicators: [],
  }} onClose={() => {}} />);
  expect(screen.getByText("10/01/2030 10:00")).toBeTruthy();
  expect(screen.queryByText("evaluation.reevaluationDate:")).toBeNull();
});
