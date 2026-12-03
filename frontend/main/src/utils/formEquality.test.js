import { describe, expect, it } from "vitest";
import { areValuesEqual, isFormDirty } from "./formEquality";

describe("formEquality", () => {
  it("handles primitives including NaN", () => {
    expect(areValuesEqual("a", "a")).toBe(true);
    expect(areValuesEqual("a", "b")).toBe(false);
    expect(areValuesEqual(NaN, NaN)).toBe(true);
    expect(areValuesEqual(null, undefined)).toBe(false);
  });

  it("deeply compares nested objects and arrays", () => {
    const a = {
      title: "Program",
      phases: [{ id: 1, name: "Phase 1", tasks: ["t1", "t2"] }],
      constraints: { min_gpa: 70, allowed_cities: ["damascus"] },
    };
    const b = {
      title: "Program",
      phases: [{ id: 1, name: "Phase 1", tasks: ["t1", "t2"] }],
      constraints: { min_gpa: 70, allowed_cities: ["damascus"] },
    };
    expect(areValuesEqual(a, b)).toBe(true);
    expect(isFormDirty(a, b)).toBe(false);

    const c = {
      ...b,
      constraints: { ...b.constraints, allowed_cities: ["aleppo"] },
    };
    expect(isFormDirty(a, c)).toBe(true);
    expect(isFormDirty([1, 2], { 0: 1, 1: 2 })).toBe(true);
  });

  it("compares Date, RegExp, and File references accurately", () => {
    const d1 = new Date("2026-12-01T10:00:00Z");
    const d2 = new Date("2026-12-01T10:00:00Z");
    const d3 = new Date("2026-12-02T10:00:00Z");
    expect(areValuesEqual(d1, d2)).toBe(true);
    expect(areValuesEqual(d1, d3)).toBe(false);
    expect(areValuesEqual(/abc/gi, /abc/gi)).toBe(true);
    expect(areValuesEqual(/abc/g, /abc/i)).toBe(false);

    const file1 = new File(["hello"], "photo.png", { type: "image/png" });
    const file2 = new File(["hello"], "photo.png", { type: "image/png" });
    expect(areValuesEqual({ image: null }, { image: file1 })).toBe(false);
    expect(areValuesEqual({ image: file1 }, { image: file1 })).toBe(true);
    expect(areValuesEqual({ image: file1 }, { image: file2 })).toBe(false);
  });
});
