import { createRoot } from "react-dom/client";
import Editor from "./Editor";
import type { FieldProps } from "./types";
import "./field.css";

export function mount(selector: string, props: FieldProps) {
  const el = document.querySelector(selector);
  if (!el) return;
  const root = createRoot(el);
  root.render(<Editor {...props} />);

  // Slideouts and Matrix entries remove fields from the page without telling
  // them, so unmount once the container leaves the document. That destroys
  // the OpenSeadragon viewer and its window listeners.
  const observer = new MutationObserver(() => {
    if (!el.isConnected) {
      observer.disconnect();
      root.unmount();
    }
  });
  observer.observe(document.body, { childList: true, subtree: true });
}
