import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { createRef, useState } from "react";
import { afterEach, expect, it, vi } from "vitest";
import i18n from "../../i18n";
import { Field, Input, Select, Textarea } from "./Field";

afterEach(cleanup);

it("preserves native form submission, labels and required semantics", () => {
  const ref = createRef();
  const submit = vi.fn(event => event.preventDefault());
  render(<form onSubmit={submit}>
    <Field label="Name"><Input name="name" defaultValue="Example" required ref={ref} /></Field>
    <Field label="Date"><Input type="date" name="date" defaultValue="2026-12-06" /></Field>
    <Field label="Program"><Select name="program" defaultValue="a"><option value="a">A</option></Select></Field>
    <Field label="Notes"><Textarea name="notes" rows={2} /></Field>
    <button>Save</button>
  </form>);
  const name = screen.getByRole("textbox", { name: "Name" });
  expect(ref.current).toBe(name);
  expect(name.required).toBe(true);
  expect(name.closest("label").querySelector("[data-required-indicator]").getAttribute("aria-hidden")).toBe("true");
  expect(screen.getByLabelText("Date").value).toBe("2026-12-06");
  expect(screen.getByRole("combobox").value).toBe("a");
  expect(screen.getByLabelText("Notes").rows).toBe(2);
  fireEvent.click(screen.getByRole("button", { name: "Save" }));
  expect(submit).toHaveBeenCalledOnce();
});

it("associates help and errors after blur without replacing the input", () => {
  function Example() {
    const [error, setError] = useState("");
    return <>
      <p id="existing">Existing description</p>
      <Field label="Name" help="Use your full name." error={error}>
        <Input aria-describedby="existing" onBlur={() => setError("Enter a name.")}
          onChange={() => setError("")} />
      </Field>
    </>;
  }
  render(<Example />);
  const input = screen.getByRole("textbox", { name: "Name" });
  expect(input.getAttribute("aria-invalid")).toBeNull();
  fireEvent.blur(input);
  const error = screen.getByText("Enter a name.");
  expect(error.closest("[aria-live]").getAttribute("aria-live")).toBe("polite");
  expect(input.getAttribute("aria-invalid")).toBe("true");
  expect(input.getAttribute("aria-describedby").split(" ")).toEqual([
    "existing", screen.getByText("Use your full name.").id, error.closest("p").id,
  ]);
  fireEvent.change(input, { target: { value: "Example" } });
  expect(screen.getByRole("textbox", { name: "Name" })).toBe(input);
  expect(input.getAttribute("aria-invalid")).toBeNull();
});

it("retains native readonly and disabled behavior", () => {
  render(<>
    <Field label="Reference"><Input readOnly value="REF" /></Field>
    <Field label="Program" help="Locked for this record.">
      <Select disabled><option>A</option></Select>
    </Field>
  </>);
  const reference = screen.getByLabelText("Reference");
  expect(reference.readOnly).toBe(true);
  expect(reference.disabled).toBe(false);
  const program = screen.getByLabelText("Program");
  expect(program.disabled).toBe(true);
  expect(document.getElementById(program.getAttribute("aria-describedby")).textContent).toBe("Locked for this record.");
});

it("localizes native validation without submitting or replacing the control", async () => {
  await i18n.changeLanguage("ar");
  const submit = vi.fn(event => event.preventDefault());
  try {
    render(<>
      <form id="localized-form" onSubmit={submit}>
        <Field label="Email" localizeValidation>
          <Input name="email" type="email" required />
        </Field>
      </form>
      <button form="localized-form" type="submit">Save</button>
    </>);
    const input = screen.getByRole("textbox", { name: "Email" });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    expect(submit).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(input);
    expect(document.getElementById(input.getAttribute("aria-describedby")).textContent)
      .toBe(i18n.t("formValidation.required"));
    fireEvent.change(input, { target: { value: "invalid" } });
    expect(screen.getByText(i18n.t("formValidation.email"))).toBeTruthy();
    fireEvent.change(input, { target: { value: "example@example.test" } });
    expect(input.getAttribute("aria-invalid")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    expect(submit).toHaveBeenCalledOnce();
  } finally {
    await i18n.changeLanguage("en");
  }
});
