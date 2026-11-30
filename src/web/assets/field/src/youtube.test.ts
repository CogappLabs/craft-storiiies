import { describe, expect, it } from "vitest";
import { parseYoutubeId } from "./youtube";

describe("parseYoutubeId", () => {
  it.each([
    "https://www.youtube.com/watch?v=dQw4w9WgXcQ",
    "https://youtu.be/dQw4w9WgXcQ",
    "https://m.youtube.com/watch?v=dQw4w9WgXcQ&t=42",
    "https://www.youtube.com/shorts/dQw4w9WgXcQ",
    "https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ",
  ])("reads the ID from %s", (url) => {
    expect(parseYoutubeId(url)).toBe("dQw4w9WgXcQ");
  });

  it.each([
    "dQw4w9WgXcQ",
    "https://vimeo.com/123456",
    "https://www.youtube.com/watch?v=short",
    "https://evil.example/youtube.com/watch?v=dQw4w9WgXcQ",
  ])("rejects %s", (input) => {
    expect(parseYoutubeId(input)).toBeNull();
  });
});
