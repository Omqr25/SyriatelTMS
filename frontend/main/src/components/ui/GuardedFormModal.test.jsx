import { useState } from "react";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import i18n from "../../i18n";
import GuardedFormModal from "./GuardedFormModal";

const INITIAL = { name: "", notes: "" };

function TestBooleanForm({ onClose, onDiscard = vi.fn(), isSubmitting = false, externalDirty }) {
  const [values, setValues] = useState(INITIAL);
  const [open, setOpen] = useState(true);

  if (!open) return <button type="button" onClick={() => setOpen(true)}>Reopen</button>;

  const handleClose = () => {
    setOpen(false);
    onClose?.();
  };

  return (
    <div>
      <button type="button">Trigger</button>
      <GuardedFormModal
        title="Edit Item"
        isDirty={externalDirty}
        initialValues={externalDirty === undefined ? INITIAL : undefined}
        currentValues={externalDirty === undefined ? values : undefined}
        isSubmitting={isSubmitting}
        onClose={handleClose}
        onDiscard={() => {
          setValues(INITIAL);
          onDiscard();
        }}
      >
        {({ requestClose, forceClose }) => (
          <form
            onSubmit={(e) => {
              e.preventDefault();
              forceClose();
            }}
          >
            <label>
              Name
              <input
                name="name"
                value={values.name}
                onChange={(e) => setValues((prev) => ({ ...prev, name: e.target.value }))}
              />
            </label>
            <label>
              Notes
              <textarea
                name="notes"
                value={values.notes}
                onChange={(e) => setValues((prev) => ({ ...prev, notes: e.target.value }))}
              />
            </label>
            <button type="button" onClick={requestClose}>Cancel</button>
            <button type="submit">Submit</button>
          </form>
        )}
      </GuardedFormModal>
    </div>
  );
}

beforeEach(async () => {
  await i18n.changeLanguage("en");
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("GuardedFormModal and useModalCloseGuard", () => {
  it("immediately closes when !isDirty via backdrop, Escape, X, and Cancel without confirmation", () => {
    const closeSpy = vi.fn();
    const { unmount } = render(<TestBooleanForm onClose={closeSpy} />);

    const overlay = screen.getByRole("dialog", { name: "Edit Item" }).parentElement;
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);
    expect(closeSpy).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog")).toBeNull();
    unmount();

    const closeEscape = vi.fn();
    const view2 = render(<TestBooleanForm onClose={closeEscape} />);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(closeEscape).toHaveBeenCalledTimes(1);
    view2.unmount();

    const closeX = vi.fn();
    const view3 = render(<TestBooleanForm onClose={closeX} />);
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    expect(closeX).toHaveBeenCalledTimes(1);
    view3.unmount();

    const closeCancel = vi.fn();
    render(<TestBooleanForm onClose={closeCancel} />);
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(closeCancel).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
  });

  it("returns to !isDirty when edited value is reverted back to initial", () => {
    const closeSpy = vi.fn();
    render(<TestBooleanForm onClose={closeSpy} />);
    const input = screen.getByLabelText("Name");
    fireEvent.change(input, { target: { value: "Draft" } });
    fireEvent.change(input, { target: { value: "" } });

    fireEvent.keyDown(document, { key: "Escape" });
    expect(closeSpy).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
  });

  it("shakes the modal (~300ms) on dirty backdrop click without closing or opening confirm dialog", () => {
    vi.useFakeTimers();
    const closeSpy = vi.fn();
    render(<TestBooleanForm onClose={closeSpy} />);

    const input = screen.getByLabelText("Name");
    fireEvent.change(input, { target: { value: "Unsaved" } });

    const dialog = screen.getByRole("dialog", { name: "Edit Item" });
    const overlay = dialog.parentElement;

    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);

    expect(closeSpy).not.toHaveBeenCalled();
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
    expect(dialog.getAttribute("data-shaking")).toBe("true");

    act(() => {
      vi.advanceTimersByTime(300);
    });
    expect(dialog.getAttribute("data-shaking")).toBeNull();

    // Subsequent blocked backdrop click triggers shake again.
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);
    expect(dialog.getAttribute("data-shaking")).toBe("true");
  });

  it("ignores drag-out backdrop clicks (mousedown inside input, mouseup/click on overlay)", () => {
    const closeSpy = vi.fn();
    render(<TestBooleanForm onClose={closeSpy} />);

    const dialog = screen.getByRole("dialog", { name: "Edit Item" });
    const overlay = dialog.parentElement;
    const input = screen.getByLabelText("Name");

    // Highlight text inside input and release outside on backdrop (both clean and dirty).
    fireEvent.mouseDown(input);
    fireEvent.mouseUp(overlay);
    fireEvent.click(overlay);
    expect(closeSpy).not.toHaveBeenCalled();
    expect(dialog.getAttribute("data-shaking")).toBeNull();

    // Also verify when dirty.
    fireEvent.change(input, { target: { value: "Text" } });
    fireEvent.mouseDown(input);
    fireEvent.mouseUp(overlay);
    fireEvent.click(overlay);
    expect(closeSpy).not.toHaveBeenCalled();
    expect(dialog.getAttribute("data-shaking")).toBeNull();

    // Verify mousedown on overlay + mouseup inside dialog also does nothing.
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(input);
    expect(closeSpy).not.toHaveBeenCalled();
  });

  it("intercepts X, Cancel, and Escape when dirty, keeps focus on Keep Editing, and handles Escape/Keep Editing/Discard", () => {
    const closeSpy = vi.fn();
    const discardSpy = vi.fn();
    render(<TestBooleanForm onClose={closeSpy} onDiscard={discardSpy} />);

    const input = screen.getByLabelText("Name");
    input.focus();
    fireEvent.change(input, { target: { value: "Unsaved Title" } });

    // Trigger via Escape
    fireEvent.keyDown(document, { key: "Escape" });

    const confirmDialog = screen.getByRole("dialog", { name: "Discard unsaved changes?" });
    expect(confirmDialog).toBeTruthy();
    expect(within(confirmDialog).getByText("Your entered data will be lost.")).toBeTruthy();
    expect(Number(confirmDialog.parentElement.style.zIndex)).toBeGreaterThan(60);

    const keepBtn = within(confirmDialog).getByRole("button", { name: "Keep Editing" });
    const discardBtn = within(confirmDialog).getByRole("button", { name: "Discard" });
    expect(document.activeElement).toBe(keepBtn);

    // Focus traps inside confirmation dialog (wraps first <-> last).
    fireEvent.keyDown(document, { key: "Tab", shiftKey: true });
    expect(document.activeElement).toBe(discardBtn);
    fireEvent.keyDown(document, { key: "Tab" });
    expect(document.activeElement).toBe(keepBtn);

    // Pressing Escape dismisses ONLY the confirmation dialog and returns focus to the form input.
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
    expect(screen.getByRole("dialog", { name: "Edit Item" })).toBeTruthy();
    expect(document.activeElement).toBe(input);
    expect(input.value).toBe("Unsaved Title");

    // Clicking Cancel opens confirmation, and Keep Editing restores focus.
    input.focus();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    fireEvent.click(screen.getByRole("button", { name: "Keep Editing" }));
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
    expect(document.activeElement).toBe(input);

    // Clicking X opens confirmation, and Discard closes both modals & resets form state.
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(discardSpy).toHaveBeenCalledTimes(1);
    expect(closeSpy).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("attaches and removes window beforeunload listener strictly when open and dirty", () => {
    const view = render(<TestBooleanForm />);

    const fireUnload = () => {
      const event = new Event("beforeunload", { cancelable: true });
      window.dispatchEvent(event);
      return event;
    };

    // Clean -> not prevented
    expect(fireUnload().defaultPrevented).toBe(false);

    // Dirty -> prevented
    const input = screen.getByLabelText("Name");
    fireEvent.change(input, { target: { value: "Dirty" } });
    expect(fireUnload().defaultPrevented).toBe(true);

    // Reverted back to clean -> removed
    fireEvent.change(input, { target: { value: "" } });
    expect(fireUnload().defaultPrevented).toBe(false);

    // Dirty again, then unmount -> removed
    fireEvent.change(input, { target: { value: "Dirty again" } });
    expect(fireUnload().defaultPrevented).toBe(true);
    view.unmount();
    expect(fireUnload().defaultPrevented).toBe(false);
  });

  it("bypasses close guards and beforeunload on successful submission via forceClose", () => {
    const closeSpy = vi.fn();
    render(<TestBooleanForm onClose={closeSpy} />);

    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Ready" } });
    fireEvent.click(screen.getByRole("button", { name: "Submit" }));

    expect(closeSpy).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog")).toBeNull();

    const event = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(false);
  });

  it("supports boolean isDirty (e.g. React Hook Form formState.isDirty) and ignores close while submitting", () => {
    const closeSpy = vi.fn();
    const view = render(<TestBooleanForm onClose={closeSpy} externalDirty={true} isSubmitting={true} />);

    const dialog = screen.getByRole("dialog", { name: "Edit Item" });
    const overlay = dialog.parentElement;

    fireEvent.keyDown(document, { key: "Escape" });
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    expect(closeSpy).not.toHaveBeenCalled();
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();
    expect(dialog.getAttribute("data-shaking")).toBeNull();

    view.rerender(<TestBooleanForm onClose={closeSpy} externalDirty={true} isSubmitting={false} />);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
  });

  it("renders Arabic labels in RTL mode", async () => {
    await i18n.changeLanguage("ar");
    render(<TestBooleanForm externalDirty={true} />);
    fireEvent.keyDown(document, { key: "Escape" });
    const confirmDialog = screen.getByRole("dialog", { name: "تجاهل التغييرات غير المحفوظة؟" });
    expect(within(confirmDialog).getByText("ستفقد البيانات التي أدخلتها.")).toBeTruthy();
    expect(within(confirmDialog).getByRole("button", { name: "متابعة التعديل" })).toBeTruthy();
    expect(within(confirmDialog).getByRole("button", { name: "تجاهل" })).toBeTruthy();
  });
});
