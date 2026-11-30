type CraftElementInfo = {
  id: number;
  label: string;
  $element: ArrayLike<HTMLElement>;
};

declare const Craft: {
  createElementSelectorModal(
    elementType: string,
    settings: {
      multiSelect?: boolean;
      criteria?: Record<string, unknown>;
      onSelect: (elements: CraftElementInfo[]) => void;
    },
  ): unknown;
};
declare module "*.css";
