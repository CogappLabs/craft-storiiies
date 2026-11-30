/** Translates through Craft, using the messages StoriiiesField registers. */
export const t = (message: string, params?: Record<string, string | number>) =>
  Craft.t("storiiies", message, params);
