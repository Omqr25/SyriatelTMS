import { expect, it } from "vitest";
import { meetsPasswordPolicy } from "./passwordPolicy";

it("requires letters, numbers and 12 characters within the bcrypt byte limit", () => {
  for (const value of ["short123", "only-letters", "123456789012", "أ".repeat(36) + "1"]) {
    expect(meetsPasswordPolicy(value)).toBe(false);
  }
  expect(meetsPasswordPolicy("Abcdefghij1!")).toBe(true);
  expect(meetsPasswordPolicy("أ".repeat(34) + "Aa1!")).toBe(true);
});

it("honors the server's minimum", () => {
  expect(meetsPasswordPolicy("ValidChoice1!", 16)).toBe(false);
  expect(meetsPasswordPolicy("LongEnoughChoice1!", 16)).toBe(true);
});

it.each(["lowercaseonly1!", "UPPERCASEONLY1!", "UpperLower1234"])("rejects missing case or symbol in %s", (value) => {
  expect(meetsPasswordPolicy(value)).toBe(false);
});
