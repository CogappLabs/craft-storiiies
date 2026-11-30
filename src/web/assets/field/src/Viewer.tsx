import OpenSeadragon from "openseadragon";
import { useCallback, useEffect, useRef, useState } from "react";
import { drawRect, getScale, readRect, windowToImage } from "./geometry";
import {
  ARROW_STEPS,
  applyResize,
  clampRect,
  getHandlePositions,
  handleCursors,
  type ResizeHandle,
} from "./rect";
import { t } from "./t";
import type { Annotation, Mode, Rect } from "./types";

const SVG_NS = "http://www.w3.org/2000/svg";
const PIN_SCALE = 1.5;
const COLOURS = {
  cream: "#ebebe1",
  charcoal: "#282828",
  blue: "#227bff",
  handleFill: "#ffffff",
};
// The charcoal underlay is wider than the coloured line so a dark edge
// shows on both sides of it.
const STROKE = { normal: 2, selected: 3, underlayExtra: 2 };
// A click shorter than this many screen pixels makes a default-sized region.
const MIN_DRAG = 8;

type Props = {
  /** An info.json URL, or an OpenSeadragon tile source object. */
  tileSource: string | object;
  /** Changes when tileSource does; the viewer is rebuilt on change. */
  sourceKey: string;
  readOnly: boolean;
  annotations: Annotation[];
  mode: Mode;
  selectedId: string | null;
  placing: boolean;
  onSelect: (id: string | null) => void;
  onUpdate: (id: string, rect: Rect) => void;
  onPlace: (rect: Rect) => void;
  onCancelPlace: () => void;
  onImageSize: (width: number, height: number) => void;
  onError: () => void;
};

type DragInfo = {
  type: "move" | "resize";
  handle?: ResizeHandle;
  startX: number;
  startY: number;
  origRect: Rect;
  annotationId: string;
};

export default function Viewer({
  tileSource,
  sourceKey,
  readOnly,
  annotations,
  mode,
  selectedId,
  placing,
  onSelect,
  onUpdate,
  onPlace,
  onCancelPlace,
  onImageSize,
  onError,
}: Props) {
  const containerRef = useRef<HTMLDivElement>(null);
  const viewerRef = useRef<OpenSeadragon.Viewer | null>(null);
  const groupRef = useRef<SVGGElement | null>(null);
  const dragRef = useRef<DragInfo | null>(null);
  const placeStartRef = useRef<{ x: number; y: number } | null>(null);
  const placeLayerRef = useRef<HTMLButtonElement>(null);
  // Clicking a shape in the viewer selects it without zooming to it.
  const skipFitRef = useRef(false);
  const [size, setSize] = useState<{ width: number; height: number } | null>(
    null,
  );
  const [draft, setDraft] = useState<Rect | null>(null);

  const callbacks = useRef({ onSelect, onUpdate, onImageSize, onError });
  callbacks.current = { onSelect, onUpdate, onImageSize, onError };
  const annotationsRef = useRef(annotations);
  annotationsRef.current = annotations;

  // In image coordinates, so handles stay 6 screen pixels across at any zoom.
  const getHandleRadius = useCallback(() => {
    const viewer = viewerRef.current;
    const scale = viewer ? getScale(viewer) : 0;
    return scale > 0 ? 6 / scale : 60;
  }, []);

  // biome-ignore lint/correctness/useExhaustiveDependencies: tileSource is a new object each render, so sourceKey says when it changed.
  useEffect(() => {
    const container = containerRef.current;
    if (!container) return;

    let disposed = false;
    let rafId: number | null = null;
    const viewer = OpenSeadragon({
      element: container,
      tileSources: tileSource,
      showNavigationControl: false,
      gestureSettingsMouse: { clickToZoom: false, dblClickToZoom: false },
      gestureSettingsTouch: { clickToZoom: false, dblClickToZoom: false },
      visibilityRatio: 0.5,
      constrainDuringPan: false,
    });
    viewerRef.current = viewer;

    viewer.addHandler("open", () => {
      if (disposed) return;

      // A sibling of OSD's canvas so it doesn't interfere with OSD internals.
      const svg = document.createElementNS(SVG_NS, "svg");
      svg.setAttribute("class", "storiiies-overlay");
      container.appendChild(svg);
      const g = document.createElementNS(SVG_NS, "g");
      svg.appendChild(g);
      groupRef.current = g;

      let lastTransform = "";
      const syncTransform = () => {
        if (disposed) return;
        const p = viewer.viewport.pixelFromPoint(
          new OpenSeadragon.Point(0, 0),
          true,
        );
        const transform = `translate(${p.x.toFixed(3)}, ${p.y.toFixed(3)}) scale(${getScale(viewer).toFixed(6)})`;
        if (transform === lastTransform) return;
        lastTransform = transform;
        g.setAttribute("transform", transform);
      };
      const scheduleSync = () => {
        if (rafId !== null) return;
        rafId = window.requestAnimationFrame(() => {
          rafId = null;
          syncTransform();
        });
      };
      viewer.addHandler("animation", scheduleSync);
      viewer.addHandler("animation-finish", syncTransform);
      viewer.addHandler("resize", scheduleSync);
      syncTransform();

      const content = viewer.world.getItemAt(0).getContentSize();
      setSize({ width: content.x, height: content.y });
      callbacks.current.onImageSize(content.x, content.y);
    });

    viewer.addHandler("open-failed", () => {
      if (!disposed) callbacks.current.onError();
    });

    viewer.addHandler("canvas-click", (event) => {
      if ((event as unknown as { quick?: boolean }).quick) {
        callbacks.current.onSelect(null);
      }
    });

    return () => {
      disposed = true;
      if (rafId !== null) window.cancelAnimationFrame(rafId);
      groupRef.current?.ownerSVGElement?.remove();
      groupRef.current = null;
      viewer.destroy();
      viewerRef.current = null;
      setSize(null);
    };
  }, [sourceKey]);

  useEffect(() => {
    const g = groupRef.current;
    if (!size || !g) return;
    const { width: imageWidth, height: imageHeight } = size;

    // Rebuilding the SVG drops focus; put it back on the selected shape.
    const hadFocus = g.contains(document.activeElement);
    g.replaceChildren();
    const handleRadius = getHandleRadius();
    let focusTarget: SVGElement | null = null;

    for (const [index, ann] of annotations.entries()) {
      const isSelected = ann.id === selectedId;
      const origRect: Rect = {
        x: ann.x,
        y: ann.y,
        width: ann.width,
        height: ann.height,
      };
      const strokeWidth = isSelected ? STROKE.selected : STROKE.normal;

      const group = document.createElementNS(SVG_NS, "g");
      group.setAttribute("data-annotation-id", ann.id);

      let shape: SVGElement;
      if (mode === "pin") {
        shape = document.createElementNS(SVG_NS, "circle");
        shape.setAttribute("cx", String(ann.x));
        shape.setAttribute("cy", String(ann.y));
        shape.setAttribute("r", String(handleRadius * PIN_SCALE));
        shape.setAttribute("fill", isSelected ? COLOURS.blue : COLOURS.cream);
        shape.setAttribute("stroke", COLOURS.charcoal);
        shape.setAttribute("class", "annotation-pin");
      } else {
        const underlay = document.createElementNS(SVG_NS, "rect");
        underlay.setAttribute("fill", "none");
        underlay.setAttribute("stroke", COLOURS.charcoal);
        underlay.setAttribute(
          "stroke-width",
          String(strokeWidth + STROKE.underlayExtra),
        );
        underlay.setAttribute("vector-effect", "non-scaling-stroke");
        underlay.setAttribute("class", "annotation-underlay");
        for (const [key, value] of Object.entries(origRect)) {
          underlay.setAttribute(key, String(value));
        }
        group.appendChild(underlay);

        shape = document.createElementNS(SVG_NS, "rect");
        for (const [key, value] of Object.entries(origRect)) {
          shape.setAttribute(key, String(value));
        }
        shape.setAttribute("fill", "transparent");
        shape.setAttribute("stroke", isSelected ? COLOURS.blue : COLOURS.cream);
        shape.setAttribute("class", "annotation-rect");
      }
      shape.setAttribute("stroke-width", String(strokeWidth));
      shape.setAttribute("vector-effect", "non-scaling-stroke");
      shape.style.pointerEvents = "auto";
      shape.style.cursor = isSelected && !readOnly ? "move" : "pointer";
      const title = document.createElementNS(SVG_NS, "title");
      title.textContent = `${index + 1}. ${ann.text}`;
      shape.appendChild(title);

      if (isSelected && !readOnly) {
        shape.setAttribute("tabindex", "0");
        shape.setAttribute("role", "button");
        shape.setAttribute(
          "aria-label",
          mode === "region"
            ? t(
                "Annotation {number}: arrow keys move it, shift and arrow keys resize it",
                { number: index + 1 },
              )
            : t("Annotation {number}: arrow keys move it", {
                number: index + 1,
              }),
        );
        shape.addEventListener("keydown", (e) => {
          const step = ARROW_STEPS[e.key];
          const viewer = viewerRef.current;
          if (!step || !viewer) return;
          e.preventDefault();

          // 10 screen pixels per press at any zoom.
          const amount = 10 / getScale(viewer);
          const [dx, dy] = [step[0] * amount, step[1] * amount];
          const current = readRect(group);
          const next =
            e.shiftKey && mode === "region"
              ? clampRect(
                  {
                    ...current,
                    width: Math.max(10, current.width + dx),
                    height: Math.max(10, current.height + dy),
                  },
                  "resize",
                  imageWidth,
                  imageHeight,
                )
              : clampRect(
                  { ...current, x: current.x + dx, y: current.y + dy },
                  "move",
                  imageWidth,
                  imageHeight,
                );
          drawRect(group, next);
          callbacks.current.onUpdate(ann.id, next);
        });
        focusTarget = shape;
      }

      shape.addEventListener("pointerdown", (e) => {
        e.stopPropagation();
        if (!isSelected) {
          skipFitRef.current = true;
          callbacks.current.onSelect(ann.id);
          return;
        }
        if (readOnly) return;
        const viewer = viewerRef.current;
        if (!viewer) return;
        const start = windowToImage(viewer, e.clientX, e.clientY);
        dragRef.current = {
          type: "move",
          startX: start.x,
          startY: start.y,
          origRect,
          annotationId: ann.id,
        };
        for (const h of group.querySelectorAll<SVGElement>(".resize-handle")) {
          h.style.display = "none";
        }
      });
      group.appendChild(shape);

      if (isSelected && mode === "region" && !readOnly) {
        const handles = getHandlePositions(ann.x, ann.y, ann.width, ann.height);
        for (const [handle, pos] of Object.entries(handles) as [
          ResizeHandle,
          { cx: number; cy: number },
        ][]) {
          const circle = document.createElementNS(SVG_NS, "circle");
          circle.setAttribute("cx", String(pos.cx));
          circle.setAttribute("cy", String(pos.cy));
          circle.setAttribute("r", String(handleRadius));
          circle.setAttribute("fill", COLOURS.handleFill);
          circle.setAttribute("stroke", COLOURS.blue);
          circle.setAttribute("stroke-width", "2");
          circle.setAttribute("vector-effect", "non-scaling-stroke");
          circle.setAttribute("class", "resize-handle");
          circle.setAttribute("data-handle", handle);
          circle.style.pointerEvents = "auto";
          circle.style.cursor = handleCursors[handle];
          circle.addEventListener("pointerdown", (e) => {
            e.stopPropagation();
            const viewer = viewerRef.current;
            if (!viewer) return;
            const start = windowToImage(viewer, e.clientX, e.clientY);
            dragRef.current = {
              type: "resize",
              handle,
              startX: start.x,
              startY: start.y,
              origRect,
              annotationId: ann.id,
            };
          });
          group.appendChild(circle);
        }
      }

      g.appendChild(group);
    }

    if (hadFocus) focusTarget?.focus();
  }, [size, annotations, mode, selectedId, readOnly, getHandleRadius]);

  useEffect(() => {
    if (!size) return;

    const handlePointerMove = (e: PointerEvent) => {
      const drag = dragRef.current;
      const viewer = viewerRef.current;
      const group = groupRef.current?.querySelector(
        `[data-annotation-id="${drag?.annotationId}"]`,
      );
      if (!drag || !viewer || !group) return;

      const point = windowToImage(viewer, e.clientX, e.clientY);
      const dx = point.x - drag.startX;
      const dy = point.y - drag.startY;
      const next =
        drag.type === "move"
          ? {
              ...drag.origRect,
              x: drag.origRect.x + dx,
              y: drag.origRect.y + dy,
            }
          : applyResize(drag.handle ?? "se", drag.origRect, dx, dy);
      drawRect(group, clampRect(next, drag.type, size.width, size.height));
    };

    const handlePointerUp = () => {
      const drag = dragRef.current;
      if (!drag) return;
      dragRef.current = null;
      const group = groupRef.current?.querySelector(
        `[data-annotation-id="${drag.annotationId}"]`,
      );
      if (!group) return;
      for (const h of group.querySelectorAll<SVGElement>(".resize-handle")) {
        h.style.display = "";
      }
      const rect = readRect(group);
      const orig = drag.origRect;
      if (
        rect.x !== orig.x ||
        rect.y !== orig.y ||
        rect.width !== orig.width ||
        rect.height !== orig.height
      ) {
        callbacks.current.onUpdate(drag.annotationId, rect);
      }
    };

    window.addEventListener("pointermove", handlePointerMove);
    window.addEventListener("pointerup", handlePointerUp);
    return () => {
      window.removeEventListener("pointermove", handlePointerMove);
      window.removeEventListener("pointerup", handlePointerUp);
    };
  }, [size]);

  useEffect(() => {
    const viewer = viewerRef.current;
    if (!viewer || !size) return;
    const updateSizes = () => {
      const g = groupRef.current;
      if (!g) return;
      const radius = getHandleRadius();
      for (const c of g.querySelectorAll(".resize-handle")) {
        c.setAttribute("r", String(radius));
      }
      for (const c of g.querySelectorAll(".annotation-pin")) {
        c.setAttribute("r", String(radius * PIN_SCALE));
      }
    };
    viewer.addHandler("animation-finish", updateSizes);
    return () => viewer.removeHandler("animation-finish", updateSizes);
  }, [size, getHandleRadius]);

  // Bring an annotation chosen from the list into view.
  useEffect(() => {
    if (skipFitRef.current) {
      skipFitRef.current = false;
      return;
    }
    const viewer = viewerRef.current;
    const ann = annotationsRef.current.find((a) => a.id === selectedId);
    if (!viewer || !ann) return;
    if (ann.width === 0) {
      viewer.viewport.panTo(
        viewer.viewport.imageToViewportCoordinates(ann.x, ann.y),
      );
      return;
    }
    // Pad so the box isn't flush against the viewer edge.
    const padX = ann.width * 0.15;
    const padY = ann.height * 0.15;
    viewer.viewport.fitBounds(
      viewer.viewport.imageToViewportRectangle(
        ann.x - padX,
        ann.y - padY,
        ann.width + padX * 2,
        ann.height + padY * 2,
      ),
    );
  }, [selectedId]);

  useEffect(() => {
    if (placing) placeLayerRef.current?.focus();
  }, [placing]);

  // For keyboard users: a pin at the centre of the view, or a box a fifth of its size.
  const placeAtCentre = () => {
    const viewer = viewerRef.current;
    if (!viewer || !size) return;
    skipFitRef.current = true;
    const visible = viewer.viewport.viewportToImageRectangle(
      viewer.viewport.getBounds(),
    );
    const centre = {
      x: visible.x + visible.width / 2,
      y: visible.y + visible.height / 2,
    };
    if (mode === "pin") {
      onPlace({
        x: Math.min(Math.max(centre.x, 0), size.width),
        y: Math.min(Math.max(centre.y, 0), size.height),
        width: 0,
        height: 0,
      });
      return;
    }
    const side = Math.min(visible.width, visible.height) / 5;
    onPlace(
      clampRect(
        {
          x: centre.x - side / 2,
          y: centre.y - side / 2,
          width: side,
          height: side,
        },
        "move",
        size.width,
        size.height,
      ),
    );
  };

  const imagePoint = (e: React.PointerEvent) => {
    const viewer = viewerRef.current;
    if (!viewer || !size) return null;
    const p = windowToImage(viewer, e.clientX, e.clientY);
    return {
      x: Math.min(Math.max(p.x, 0), size.width),
      y: Math.min(Math.max(p.y, 0), size.height),
    };
  };

  const toScreen = (r: Rect) => {
    const viewer = viewerRef.current;
    if (!viewer) return null;
    const vp = viewer.viewport.imageToViewportRectangle(
      r.x,
      r.y,
      r.width,
      r.height,
    );
    const topLeft = viewer.viewport.pixelFromPoint(vp.getTopLeft(), true);
    const bottomRight = viewer.viewport.pixelFromPoint(
      vp.getBottomRight(),
      true,
    );
    return {
      left: topLeft.x,
      top: topLeft.y,
      width: bottomRight.x - topLeft.x,
      height: bottomRight.y - topLeft.y,
    };
  };

  const finishPlace = (e: React.PointerEvent) => {
    const start = placeStartRef.current;
    const end = imagePoint(e);
    const viewer = viewerRef.current;
    placeStartRef.current = null;
    // The author placed it where they're looking, so don't zoom to it.
    skipFitRef.current = true;
    setDraft(null);
    if (!start || !end || !viewer || !size) return;

    if (mode === "pin") {
      onPlace({ x: end.x, y: end.y, width: 0, height: 0 });
      return;
    }
    const rect = {
      x: Math.min(start.x, end.x),
      y: Math.min(start.y, end.y),
      width: Math.abs(end.x - start.x),
      height: Math.abs(end.y - start.y),
    };
    const minDrag = MIN_DRAG / getScale(viewer);
    if (rect.width < minDrag && rect.height < minDrag) {
      // A click: a box a fifth of the visible width, centred on the click.
      const visible = viewer.viewport.viewportToImageRectangle(
        viewer.viewport.getBounds(),
      );
      const side = Math.min(visible.width, visible.height) / 5;
      onPlace(
        clampRect(
          {
            x: end.x - side / 2,
            y: end.y - side / 2,
            width: side,
            height: side,
          },
          "move",
          size.width,
          size.height,
        ),
      );
      return;
    }
    onPlace(clampRect(rect, "resize", size.width, size.height));
  };

  const draftBox = draft && toScreen(draft);

  return (
    <div className="storiiies-viewer-wrap">
      <div ref={containerRef} className="storiiies-viewer" />
      {placing && (
        <button
          type="button"
          ref={placeLayerRef}
          className="storiiies-place-layer"
          aria-label={t("Place the annotation at the centre of the view")}
          onKeyDown={(e) => {
            if (e.key === "Escape") {
              // Keep Escape from also closing a slideout the field sits in.
              e.stopPropagation();
              onCancelPlace();
            } else if (e.key === "Enter" || e.key === " ") {
              e.preventDefault();
              placeAtCentre();
            }
          }}
          onPointerDown={(e) => {
            e.currentTarget.setPointerCapture(e.pointerId);
            placeStartRef.current = imagePoint(e);
          }}
          onPointerMove={(e) => {
            const start = placeStartRef.current;
            const end = start && mode === "region" ? imagePoint(e) : null;
            if (!start || !end) return;
            setDraft({
              x: Math.min(start.x, end.x),
              y: Math.min(start.y, end.y),
              width: Math.abs(end.x - start.x),
              height: Math.abs(end.y - start.y),
            });
          }}
          onPointerUp={finishPlace}
        >
          {draftBox && <div className="storiiies-draft" style={draftBox} />}
          <span className="storiiies-place-hint">
            {mode === "pin"
              ? t(
                  "Click to drop a pin, or press Enter for the centre. Esc cancels.",
                )
              : t(
                  "Drag to draw a region, click for a default box, or press Enter for the centre. Esc cancels.",
                )}
          </span>
        </button>
      )}
      {size && (
        <div className="storiiies-zoom">
          <button
            type="button"
            className="btn small"
            aria-label={t("Zoom in")}
            onClick={() => viewerRef.current?.viewport.zoomBy(1.5)}
          >
            +
          </button>
          <button
            type="button"
            className="btn small"
            aria-label={t("Zoom out")}
            onClick={() => viewerRef.current?.viewport.zoomBy(0.67)}
          >
            −
          </button>
          <button
            type="button"
            className="btn small"
            onClick={() => viewerRef.current?.viewport.goHome()}
          >
            {t("Fit")}
          </button>
        </div>
      )}
    </div>
  );
}
