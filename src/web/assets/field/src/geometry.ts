import OpenSeadragon from "openseadragon";
import { getHandlePositions } from "./rect";
import type { Rect } from "./types";

export const windowToImage = (
  viewer: OpenSeadragon.Viewer,
  clientX: number,
  clientY: number,
): { x: number; y: number } => {
  // Relative to the viewer element: OSD's window coordinates are page
  // coordinates, which drift from clientX/Y once the CP page scrolls.
  const box = viewer.element.getBoundingClientRect();
  const imagePoint = viewer.viewport.viewerElementToImageCoordinates(
    new OpenSeadragon.Point(clientX - box.left, clientY - box.top),
  );
  return { x: imagePoint.x, y: imagePoint.y };
};

// Moves an annotation's shape and handles without a React render, so drags
// and key nudges stay smooth until the pointer is released.
export const drawRect = (group: Element, r: Rect) => {
  for (const pin of group.querySelectorAll(".annotation-pin")) {
    pin.setAttribute("cx", String(r.x));
    pin.setAttribute("cy", String(r.y));
  }
  for (const rect of group.querySelectorAll(
    ".annotation-rect, .annotation-underlay",
  )) {
    rect.setAttribute("x", String(r.x));
    rect.setAttribute("y", String(r.y));
    rect.setAttribute("width", String(r.width));
    rect.setAttribute("height", String(r.height));
  }

  const handles = getHandlePositions(r.x, r.y, r.width, r.height);
  for (const [handle, pos] of Object.entries(handles)) {
    const circle = group.querySelector(`[data-handle="${handle}"]`);
    circle?.setAttribute("cx", String(pos.cx));
    circle?.setAttribute("cy", String(pos.cy));
  }
};

export const readRect = (group: Element): Rect => {
  const pin = group.querySelector(".annotation-pin");
  if (pin) {
    const num = (name: string) =>
      Math.round(Number.parseFloat(pin.getAttribute(name) || "0"));
    return { x: num("cx"), y: num("cy"), width: 0, height: 0 };
  }
  const rect = group.querySelector(".annotation-rect");
  const num = (name: string) =>
    Math.round(Number.parseFloat(rect?.getAttribute(name) || "0"));
  return {
    x: num("x"),
    y: num("y"),
    width: num("width"),
    height: num("height"),
  };
};

export const getScale = (viewer: OpenSeadragon.Viewer): number => {
  const zoom = viewer.viewport.getZoom(true);
  const containerWidth = viewer.viewport.getContainerSize().x;
  const contentFactor = viewer.world.getContentFactor();
  return (zoom * containerWidth) / contentFactor;
};
