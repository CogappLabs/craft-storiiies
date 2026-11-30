import { createRoot } from "react-dom/client";
import Editor from "./Editor";
import type { FieldProps } from "./types";
import "./field.css";

export function mount(selector: string, props: FieldProps) {
  const el = document.querySelector(selector);
  if (el) createRoot(el).render(<Editor {...props} />);
}
