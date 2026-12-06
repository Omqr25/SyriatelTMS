import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { Pencil } from "lucide-react";
import { createRef } from "react";
import { afterEach, expect, it, vi } from "vitest";
import Button from "./Button";
import TableActionButton from "./TableActionButton";

afterEach(cleanup);

it("forwards the ref and preserves native button and submit behavior", () => {
  const ref = createRef();
  const submit = vi.fn(event => event.preventDefault());
  render(<form onSubmit={submit}>
    <Button ref={ref}>Cancel</Button>
    <Button type="submit">Save</Button>
  </form>);
  fireEvent.click(ref.current);
  expect(submit).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  expect(submit).toHaveBeenCalledTimes(1);
});

it("keeps the name while loading and prevents additional clicks", () => {
  const click = vi.fn();
  const { rerender } = render(<Button loading onClick={click}>Save</Button>);
  const button = screen.getByRole("button", { name: "Save" });
  expect(button.disabled).toBe(true);
  expect(button.getAttribute("aria-busy")).toBe("true");
  fireEvent.click(button);
  expect(click).not.toHaveBeenCalled();

  rerender(<Button disabled disabledReason="No permission">Save</Button>);
  expect(button.title).toBe("No permission");
  expect(button.getAttribute("aria-busy")).toBeNull();
});

it("gives a localized icon action a name independently of its tooltip", () => {
  const edit = vi.fn();
  render(<TableActionButton label="تعديل" icon={Pencil} onClick={edit} />);
  const button = screen.getByRole("button", { name: "تعديل" });
  expect(button.textContent).toBe("");
  fireEvent.focus(button);
  expect(screen.getByText("تعديل").getAttribute("aria-hidden")).toBe("true");
  fireEvent.click(button);
  expect(edit).toHaveBeenCalledTimes(1);
});
