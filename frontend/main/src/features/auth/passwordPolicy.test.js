import { expect, it } from "vitest";
import { meetsPasswordPolicy } from "./passwordPolicy";

it("requires letters, numbers and 12 characters within the bcrypt byte limit", () => {
  for (const value of ["short123", "only-letters", "123456789012", "أ".repeat(36) + "1"]) {
    expect(meetsPasswordPolicy(value)).toBe(false);
  }
  expect(meetsPasswordPolicy("abcdefghijk1")).toBe(true);
  expect(meetsPasswordPolicy("أ".repeat(35) + "12")).toBe(true);
});

it.each(["lowercaseonly1!", "UpperLower1234"])("rejects missing case or symbol in %s", (value) => {
  expect(meetsPasswordPolicy(value)).toBe(false);
});
