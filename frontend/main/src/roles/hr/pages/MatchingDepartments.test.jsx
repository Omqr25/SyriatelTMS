import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import i18n from "../../../i18n";
import * as matching from "../../../Api/HrApi/matchingApi";
import { getDepartmentsApi, updateDepartmentApi } from "../../../Api/HrApi/departmentsApi";
import DepartmentsPage from "./DepartmentsPage";

vi.mock("../../../Api/HrApi/matchingApi");
vi.mock("../../../Api/HrApi/departmentsApi");

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

it("opens a department card, updates its description and manages permanent positions", async () => {
  await i18n.changeLanguage("en");
  getDepartmentsApi.mockResolvedValue({ data: [{ id: 3, name: "Technology", location: "Damascus" }] });
  const row = { id: 5, department_id: 3, title: "Analyst", min_seats: 1, max_seats: 3, revision: 2 };
  matching.getPositionDefinitions.mockResolvedValue([row]);
  render(<MemoryRouter><DepartmentsPage /></MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: /Technology/ }));
  await screen.findByText("Analyst");
  expect(matching.getPositionDefinitions).toHaveBeenCalledWith(3, expect.anything());
  fireEvent.click(screen.getByRole("button", { name: "Edit department" }));
  fireEvent.change(screen.getByLabelText("Department description (optional)"), { target: { value: "Support" } });
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  await waitFor(() => expect(updateDepartmentApi).toHaveBeenCalledWith(3, expect.objectContaining({ description: "Support" })));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  fireEvent.click(screen.getByRole("button", { name: "View position" }));
  expect(screen.getByLabelText("Position title").matches(":disabled")).toBe(true);
  fireEvent.click(within(screen.getByRole("dialog")).getByText("Close"));
  for (const action of ["Add position", "Edit position"]) {
    fireEvent.click(screen.getByRole("button", { name: action }));
    const dialog = within(screen.getByRole("dialog"));
    expect(dialog.getByLabelText("Department").disabled).toBe(true);
    fireEvent.change(dialog.getByLabelText("Position title"), { target: { value: "Planner" } });
    fireEvent.change(dialog.getByLabelText("Description"), { target: { value: "Design radio networks" } });
    fireEvent.change(dialog.getByLabelText("Default minimum seats"), { target: { value: "6" } });
    fireEvent.click(dialog.getByRole("button", { name: "Save" }));
    expect(dialog.getByRole("alert").textContent).toContain("Minimum seats");
    fireEvent.change(dialog.getByLabelText("Default maximum seats"), { target: { value: "8" } });
    fireEvent.click(dialog.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(matching.saveDefinition).toHaveBeenLastCalledWith(action === "Add position" ? undefined : row,
      expect.objectContaining({ department_id: 3, title: "Planner", max_seats: 8 }), "en");
  }
  fireEvent.click(screen.getByRole("button", { name: "Archive position" }));
  expect(matching.archiveDefinition).not.toHaveBeenCalled();
  fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Archive position" }));
  await waitFor(() => expect(matching.archiveDefinition).toHaveBeenCalledWith(row, "en"));
});
