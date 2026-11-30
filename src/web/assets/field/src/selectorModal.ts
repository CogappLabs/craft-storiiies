import { useRef } from "react";

const modals = new Map<string, CraftModal>();
const handlers = new Map<string, (elements: CraftElementInfo[]) => void>();

/**
 * Opens Craft's asset selector modal. One modal is shared per kind and set of
 * sources, however many annotations or fields use it, and the selection goes
 * to whichever caller opened it last.
 */
export function useAssetModal(
  kind: "image" | "audio",
  multiSelect: boolean,
  sources: string[] | null,
  onSelect: (elements: CraftElementInfo[]) => void,
) {
  const latest = useRef(onSelect);
  latest.current = onSelect;
  const key = JSON.stringify([kind, multiSelect, sources]);

  return () => {
    handlers.set(key, (elements) => latest.current(elements));
    const modal = modals.get(key);
    if (modal) {
      modal.show();
      return;
    }
    modals.set(
      key,
      Craft.createElementSelectorModal("craft\\elements\\Asset", {
        multiSelect,
        sources,
        criteria: { kind: [kind] },
        onSelect: (elements) => handlers.get(key)?.(elements),
      }),
    );
  };
}
