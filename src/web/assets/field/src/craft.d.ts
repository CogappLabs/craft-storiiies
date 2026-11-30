type CraftElementInfo = {
  id: number;
  label: string;
  $element: ArrayLike<HTMLElement>;
};

type CraftModal = { show(): void };

declare const Craft: {
  t(
    category: string,
    message: string,
    params?: Record<string, string | number>,
  ): string;
  createElementSelectorModal(
    elementType: string,
    settings: {
      multiSelect?: boolean;
      criteria?: Record<string, unknown>;
      onSelect: (elements: CraftElementInfo[]) => void;
    },
  ): CraftModal;
  sendActionRequest<T>(
    method: string,
    action: string,
    options?: { data?: Record<string, unknown> },
  ): Promise<{ data: T }>;
  cp: { displayError(message: string): void };
};
declare module "*.css";
