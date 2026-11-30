import type { Rect } from "./types";

export type ResizeHandle = "nw" | "n" | "ne" | "e" | "se" | "s" | "sw" | "w";

export const getHandlePositions = (
  x: number,
  y: number,
  w: number,
  h: number,
): Record<ResizeHandle, { cx: number; cy: number }> => ({
  nw: { cx: x, cy: y },
  n: { cx: x + w / 2, cy: y },
  ne: { cx: x + w, cy: y },
  e: { cx: x + w, cy: y + h / 2 },
  se: { cx: x + w, cy: y + h },
  s: { cx: x + w / 2, cy: y + h },
  sw: { cx: x, cy: y + h },
  w: { cx: x, cy: y + h / 2 },
});

export const applyResize = (
  handle: ResizeHandle,
  origRect: Rect,
  dx: number,
  dy: number,
): Rect => {
  let { x, y, width, height } = origRect;
  const minSize = 10;

  switch (handle) {
    case "nw":
      x += dx;
      y += dy;
      width -= dx;
      height -= dy;
      break;
    case "n":
      y += dy;
      height -= dy;
      break;
    case "ne":
      y += dy;
      width += dx;
      height -= dy;
      break;
    case "e":
      width += dx;
      break;
    case "se":
      width += dx;
      height += dy;
      break;
    case "s":
      height += dy;
      break;
    case "sw":
      x += dx;
      width -= dx;
      height += dy;
      break;
    case "w":
      x += dx;
      width -= dx;
      break;
  }

  if (width < minSize) {
    if (handle.includes("w")) x = origRect.x + origRect.width - minSize;
    width = minSize;
  }
  if (height < minSize) {
    if (handle.includes("n")) y = origRect.y + origRect.height - minSize;
    height = minSize;
  }

  return {
    x: Math.round(x),
    y: Math.round(y),
    width: Math.round(width),
    height: Math.round(height),
  };
};

export const clampRect = (
  r: Rect,
  type: "move" | "resize",
  imageWidth: number,
  imageHeight: number,
): Rect => {
  const x = Math.max(0, r.x);
  const y = Math.max(0, r.y);
  return type === "move"
    ? {
        x: Math.round(Math.min(x, imageWidth - r.width)),
        y: Math.round(Math.min(y, imageHeight - r.height)),
        width: Math.round(r.width),
        height: Math.round(r.height),
      }
    : {
        x: Math.round(x),
        y: Math.round(y),
        width: Math.round(Math.min(r.width, imageWidth - x)),
        height: Math.round(Math.min(r.height, imageHeight - y)),
      };
};

export const ARROW_STEPS: Record<string, [number, number]> = {
  ArrowLeft: [-1, 0],
  ArrowRight: [1, 0],
  ArrowUp: [0, -1],
  ArrowDown: [0, 1],
};

export const handleCursors: Record<ResizeHandle, string> = {
  nw: "nwse-resize",
  n: "ns-resize",
  ne: "nesw-resize",
  e: "ew-resize",
  se: "nwse-resize",
  s: "ns-resize",
  sw: "nesw-resize",
  w: "ew-resize",
};
