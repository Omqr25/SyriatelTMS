import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import i18n from "../../../i18n";
import * as api from "../../../Api/HrApi/traineesApi";
import EnrollmentDialog from "./EnrollmentDialog";

vi.mock("../../../Api/HrApi/traineesApi");

const options = { version: 0, positions: [{ id: 2, title: "Data", remaining: 0 }] };
const show = (status = "accepted") => render(
  <EnrollmentDialog applicant={{ id: 7, name: "Sam", status }} onClose={vi.fn()} onSaved={vi.fn()} />,
);
beforeEach(async () => { await i18n.changeLanguage("en"); });
afterEach(() => { cleanup(); vi.resetAllMocks(); });

it("allows an association with a full position without selecting a seat", async () => {
  api.getPlacement.mockResolvedValue(options);
  show();
  const [association, reservation] = await screen.findAllByRole("combobox");
  expect(reservation.options[1].disabled).toBe(true);
  fireEvent.change(association, { target: { value: "2" } });
  expect(reservation.value).toBe("");
  fireEvent.click(screen.getByRole("button", { name: i18n.t("hr:interviews.activateAccount") }));
  expect(api.activeTraineeAccountApi).toHaveBeenCalledWith(7, "en", { position_id: 2, reserved_position_id: null });
});

it("keeps basic activation available if loading choices fails", async () => {
  api.getPlacement.mockRejectedValue(new Error());
  show();
  await screen.findByRole("alert");
  fireEvent.click(screen.getByRole("button", { name: i18n.t("hr:interviews.activateAccount") }));
  expect(api.activeTraineeAccountApi).toHaveBeenCalledWith(7, "en", { position_id: null, reserved_position_id: null });
});

it("explicitly releases a seat while keeping the association and checking the version", async () => {
  await i18n.changeLanguage("ar");
  api.getPlacement.mockResolvedValue({ ...options, position_id: 2, reserved_position_id: 2, version: 3 });
  show("active");
  const controls = await screen.findAllByRole("combobox");
  fireEvent.change(controls[1], { target: { value: "" } });
  expect(screen.getByText(i18n.t("hr:enrollment.release"))).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: i18n.t("common:action.save") }));
  await waitFor(() => expect(api.updatePlacement).toHaveBeenCalledWith(7, { position_id: 2, reserved_position_id: null, version: 3 }));
});
