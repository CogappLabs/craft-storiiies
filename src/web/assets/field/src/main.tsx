import { createRoot, type Root } from "react-dom/client";
import Editor from "./Editor";
import type { FieldProps } from "./types";
import "./field.css";

// Slideouts and Matrix entries remove fields from the page without telling
// them, so one observer unmounts each editor once its container leaves the
// document. That destroys its OpenSeadragon viewer and window listeners.
const mounted = new Map<Element, Root>();
const observer = new MutationObserver(() => {
  for (const [el, root] of mounted) {
    if (!el.isConnected) {
      mounted.delete(el);
      root.unmount();
    }
  }
  if (mounted.size === 0) observer.disconnect();
});

export function mount(selector: string, props: FieldProps) {
  const el = document.querySelector(selector);
  if (!el) return;
  const root = createRoot(el);
  root.render(<Editor {...props} />);
  if (mounted.size === 0) {
    observer.observe(document.body, { childList: true, subtree: true });
  }
  mounted.set(el, root);
}
