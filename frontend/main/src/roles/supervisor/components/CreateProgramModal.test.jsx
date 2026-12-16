import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import i18n from "../../../i18n";
import CreateProgramModal from "./createProgramModel";

vi.mock("../../../Api/SupervisorApi/supervisorApi", () => ({
  createProgramApi: vi.fn(),
  updateProgramApi: vi.fn(),
}));
vi.mock("./CreateTaskModal", () => ({
  default: ({ onStage, onClose }) => (
    <button onClick={() => {
      // Simulate a burst of callbacks before the dialog unmounts.
      for (let i = 0; i < 51; i++) {
        onStage({ name: "Exercise", trainee_ids: [1] });
      }
      onClose();
    }}>Stage</button>
  ),
}));

afterEach(cleanup);

it.each([["en", "ltr"], ["ar", "rtl"]])("limits staging per phase in %s", async (language, direction) => {
  await i18n.changeLanguage(language);
  render(<MemoryRouter><CreateProgramModal onClose={vi.fn()} /></MemoryRouter>);
  expect(document.documentElement.dir).toBe(direction);
  const fields = document.querySelectorAll('input[name="name"], input[name^="phase-"], textarea');
  expect(fields).toHaveLength(4);
  for (const field of fields) {
    expect(field.required).toBe(true);
    expect(field.maxLength).toBe(field.tagName === "INPUT" ? 100 : 1000);
  }
  const add = () => screen.getAllByText(i18n.t("common:task.add")).map(el => el.closest("button"));
  fireEvent.click(add()[0]);
  fireEvent.click(screen.getByText("Stage"));
  expect(screen.getAllByRole("listitem")).toHaveLength(50);
  expect(add()[0].disabled).toBe(true);
  expect(screen.getByRole("status").textContent).toContain("50");
  fireEvent.click(screen.getByText(i18n.t("hr:program.addPhase")));
  expect(add()[1].disabled).toBe(false);
  fireEvent.click(screen.getAllByText(i18n.t("supervisorTask:removeStaged"))[0]);
  expect(add()[0].disabled).toBe(false);
  expect(screen.queryByRole("status")).toBeNull();
});
