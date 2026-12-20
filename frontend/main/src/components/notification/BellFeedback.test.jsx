import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { toast } from "react-toastify";
import { afterEach, expect, it, vi } from "vitest";
import BellFeedback, { BellAnchor } from "../../feedback/BellFeedback";
import { getInbox } from "../../Api/notificationApi";
import PushPreview from "./PushPreview";
import Modal from "../ui/Modal";
import DiscardChangesDialog from "../ui/DiscardChangesDialog";

vi.mock("../../Api/notificationApi", () => ({ getInbox: vi.fn() }));
vi.mock("../../context/AuthContext", () => ({ useAuth: () => ({ user: { sub: 42 } }) }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: key => key }) }));
afterEach(cleanup);

it("waits for a response to collapse before showing details of the matching push", async () => {
  getInbox.mockResolvedValue({ data: [{ id: 7, title: "Interview scheduled", description: "Tomorrow at 10" }] });
  render(<MemoryRouter><BellFeedback><header><BellAnchor /></header></BellFeedback></MemoryRouter>);
  const push = { recipient_id: "42", notification_id: "7", inbox_path: "/hr/notification/7" };
  act(() => {
    toast.success("Saved changes");
    toast(({ closeToast }) => <PushPreview push={push} role="HR" closeToast={closeToast} />, { icon: false });
  });
  const response = await screen.findByText("Saved changes");
  expect(response.closest("header")).toBeTruthy();
  expect(getInbox).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Close" }));
  expect(getInbox).not.toHaveBeenCalled();
  fireEvent.animationEnd(response.closest("[data-open]"));
  const link = await screen.findByRole("link", { name: /Interview scheduled.*Tomorrow at 10/ });
  expect(link.getAttribute("href")).toBe("/hr/notification/7");
  expect(getInbox).toHaveBeenCalledWith(1, expect.any(AbortSignal), { notificationId: "7" });
});

it("keeps the active error in the top dialog and returns it to the toolbar on close", async () => {
  const close = vi.fn();
  const view = (form, discard) => (
    <BellFeedback>
      <header><BellAnchor /></header>
      {form && <Modal title="Edit announcement" onClose={close}><input aria-label="Title" /></Modal>}
      <DiscardChangesDialog open={discard} title="Discard edits?" onKeepEditing={close} />
    </BellFeedback>
  );

  const { rerender } = render(view(true, false));
  const form = screen.getByRole("dialog", { name: "Edit announcement" });
  act(() => { toast.error("Choose an audience with active trainees."); });
  const error = await within(form).findByRole("alert");
  expect(error.textContent).toContain("Choose an audience with active trainees.");

  rerender(view(true, true));
  const discard = screen.getByRole("dialog", { name: "Discard edits?" });
  expect(within(discard).getByRole("alert")).toBe(error);
  fireEvent.keyDown(document, { key: "Escape" });
  expect(close).toHaveBeenCalledTimes(1);

  rerender(view(true, false));
  expect(within(form).getByRole("alert")).toBe(error);
  fireEvent.click(within(error).getByRole("button", { name: "Close" }));
  expect(error.closest("[data-open]").dataset.open).toBe("false");
  fireEvent.animationEnd(error.closest("[data-open]"));
  expect(screen.queryByRole("alert")).toBeNull();

  act(() => { toast.success("Changes saved."); });
  const success = await within(form).findByRole("alert");
  rerender(view(false, false));
  expect(within(screen.getByRole("banner")).getByRole("alert")).toBe(success);
});
