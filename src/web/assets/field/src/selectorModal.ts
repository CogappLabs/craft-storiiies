import { useRef } from "react";

/**
 * Opens Craft's asset selector modal, made once and reused, so repeated
 * clicks don't stack new modals. The latest onSelect is always the one called.
 */
export function useAssetModal(
  kind: "image" | "audio",
  multiSelect: boolean,
  sources: string[] | null,
  onSelect: (elements: CraftElementInfo[]) => void,
) {
  const modal = useRef<CraftModal | null>(null);
  const latest = useRef(onSelect);
  latest.current = onSelect;

  return () => {
    if (modal.current) {
      modal.current.show();
      return;
    }
    modal.current = Craft.createElementSelectorModal("craft\\elements\\Asset", {
      multiSelect,
      sources,
      criteria: { kind: [kind] },
      onSelect: (elements) => latest.current(elements),
    });
  };
}
