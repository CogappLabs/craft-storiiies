export type Rect = { x: number; y: number; width: number; height: number };

export type Mode = "region" | "pin";

export const INFO_POSITIONS = [
  "top-left",
  "top-right",
  "bottom-left",
  "bottom-right",
] as const;

export type InfoPosition = (typeof INFO_POSITIONS)[number];

export type Annotation = Rect & {
  id: string;
  text: string;
  imageIds: number[];
  audioIds: number[];
  youtubeId: string | null;
};

/** Mirrors Story::toStorage() in PHP. */
export type StoryValue = {
  assetId: number | null;
  infoJsonUrl: string | null;
  width: number | null;
  height: number | null;
  serviceType: "ImageService2" | "ImageService3" | null;
  serviceProfile: string | null;
  mode: Mode;
  summary: string;
  infoPosition: InfoPosition;
  regionMarkers: boolean;
  annotations: Annotation[];
};

/** Mirrors StoriiiesField::assetPreview() in PHP. */
export type AssetPreview = {
  id: number;
  title: string;
  thumbUrl: string | null;
  /** Displayable in a browser; may be a smaller JPEG than the original. */
  url: string | null;
  width: number;
  height: number;
};

export type MediaAsset = {
  id: number;
  title: string;
  kind: string;
  thumbUrl: string | null;
};

export type FieldProps = {
  inputId: string;
  readOnly: boolean;
  /** Element source keys the asset modals are limited to, or null for all. */
  sources: string[] | null;
  value: StoryValue;
  manifestUrl: string | null;
  asset: AssetPreview | null;
  /** Keyed by asset ID. */
  mediaAssets: Record<string, MediaAsset>;
};
