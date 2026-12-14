import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import TrainingProgram from "./TrainingProgram";
import usePlan from "../../../../hooks/TraineeHooks/trainingProgramHooks";
import i18n from "../../../../i18n";

vi.mock("../../../../hooks/TraineeHooks/trainingProgramHooks");
afterEach(cleanup);

it("pages each phase independently after ownership filtering and keeps full progress", async () => {
  await i18n.changeLanguage("ar");
  const phases = ["First", "Second"].map(name => ({
    name, id: name,
    tasks: Array.from({ length: 11 }, (_, id) => ({
      id, name: `${name} ${id}`, is_mine: id !== 0, status: id === 10 ? "completed" : "pending",
    })),
  }));
  usePlan.mockReturnValue({ trainingProgram: { title: "Plan" }, trainingProgramPhases: phases });
  render(<MemoryRouter><TrainingProgram /></MemoryRouter>);
  const first = within(screen.getByRole("heading", { name: "First" }).closest("details"));
  expect(first.getAllByRole("link")).toHaveLength(9);
  expect(screen.queryByText("First 0")).toBeNull();
  expect(screen.queryByText("First 10")).toBeNull();
  const next = first.getByRole("button", { name: "الصفحة التالية" });
  expect(next.querySelector(".lucide-chevron-left")).toBeTruthy();
  fireEvent.click(next);
  expect(first.getAllByRole("link")).toHaveLength(1);
  expect(screen.getByText("First 10")).toBeTruthy();
  expect(screen.getByText("Second 1")).toBeTruthy();
  expect(first.getByRole("progressbar").max).toBe(10);
  expect(first.getByRole("progressbar").value).toBe(1);
  expect(next.disabled).toBe(true);
});
