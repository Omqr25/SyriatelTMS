import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { toast } from "react-toastify";
import { afterEach, expect, it, vi } from "vitest";
import BellFeedback, { BellAnchor } from "../../../../feedback/BellFeedback";
import { getInbox } from "../../Api/notificationApi";
import PushPreview from "./PushPreview";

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
