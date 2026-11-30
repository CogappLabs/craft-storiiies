import { describe, expect, it } from "vitest";
import { applyResize, clampRect } from "./rect";

const box = { x: 100, y: 100, width: 200, height: 100 };

describe("applyResize", () => {
  it("moves the top-left corner and keeps the opposite corner fixed", () => {
    expect(applyResize("nw", box, -20, -10)).toEqual({
      x: 80,
      y: 90,
      width: 220,
      height: 110,
    });
  });

  it("stops at the minimum size and pins the far edge", () => {
    expect(applyResize("w", box, 500, 0)).toEqual({
      x: 290,
      y: 100,
      width: 10,
      height: 100,
    });
  });
});

describe("clampRect", () => {
  it("keeps a moved box inside the image without resizing it", () => {
    expect(clampRect({ ...box, x: 950, y: -5 }, "move", 1000, 1000)).toEqual({
      x: 800,
      y: 0,
      width: 200,
      height: 100,
    });
  });

  it("trims a resized box at the image edge", () => {
    expect(
      clampRect({ ...box, x: 900, width: 300 }, "resize", 1000, 1000),
    ).toEqual({ x: 900, y: 100, width: 100, height: 100 });
  });
});
