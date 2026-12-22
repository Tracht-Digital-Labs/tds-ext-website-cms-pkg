// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useState } from "react";
import { primeRuntimeConfig } from "@tracht-digital-labs/tds-shared/api";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ImageField, MediaSiteContext } from "./ImageField";

/**
 * The image field of the structured form (logo band). What can go wrong:
 *
 *  - the upload is multipart, so it must not carry a JSON Content-Type,
 *  - the field must store only the key the server returned, never a URL or
 *    the client's file name, because the public site builds the address,
 *  - a rejected file must say why instead of leaving the old value looking saved.
 */

const KEY = "a1b2c3d4e5f6a1b2c3d4e5f6";
let calls: Array<{ url: string; method: string; init?: RequestInit }> = [];
let uploadReply: { status: number; body: unknown } = { status: 201, body: { ok: true, media: { key: KEY } } };

const pathOf = (url: string) => String(url).replace(/^https?:\/\/[^/]+/i, "");

beforeEach(() => {
  primeRuntimeConfig(null);
  calls = [];
  uploadReply = { status: 201, body: { ok: true, media: { key: KEY } } };
  vi.stubGlobal("URL", Object.assign(URL, { createObjectURL: () => "blob:preview", revokeObjectURL: () => {} }));
  vi.stubGlobal(
    "fetch",
    vi.fn(async (url: string, init?: RequestInit) => {
      const method = init?.method ?? "GET";
      calls.push({ url: pathOf(url), method, init });
      if (method === "POST") {
        const { status, body } = uploadReply;
        return { ok: status < 300, status, json: async () => body } as Response;
      }
      return { ok: true, status: 200, blob: async () => new Blob(["png"]) } as Response;
    }),
  );
});

afterEach(() => cleanup());

function Harness({ initial = "" }: { initial?: string }) {
  const [value, setValue] = useState<string>(initial);
  return (
    <MediaSiteContext.Provider value="landing">
      <label>
        Logo
        <ImageField value={value} onChange={setValue} />
      </label>
      <output data-testid="value">{value}</output>
    </MediaSiteContext.Provider>
  );
}

const png = () => new File(["\x89PNG"], "Hof Logo.png", { type: "image/png" });

describe("ImageField", () => {
  it("uploads as multipart to the site's media route and stores only the key", async () => {
    render(<Harness />);
    await userEvent.setup({ delay: null }).upload(screen.getByLabelText(/^Logo/) as HTMLInputElement, png());
    await waitFor(() => expect(screen.getByTestId("value").textContent).toBe(KEY));
    const post = calls.find((c) => c.method === "POST");
    expect(post?.url).toBe("/cms/sites/landing/media");
    expect(post?.init?.body).toBeInstanceOf(FormData);
    expect(new Headers(post?.init?.headers).get("Content-Type")).toBeNull();
  });

  it("shows a stored key's image through the panel's preview route", async () => {
    render(<Harness initial={KEY} />);
    const img = await screen.findByRole("img");
    expect(img.getAttribute("src")).toBe("blob:preview");
    expect(calls.some((c) => c.url === `/cms/sites/landing/media/${KEY}/file`)).toBe(true);
  });

  it("names a rejected file type and keeps the previous value", async () => {
    uploadReply = { status: 415, body: { error: "nope" } };
    render(<Harness initial="" />);
    await userEvent.setup({ delay: null }).upload(screen.getByLabelText(/^Logo/) as HTMLInputElement, png());
    expect(await screen.findByText(/Nur PNG, JPEG, WebP oder SVG/)).toBeTruthy();
    expect(screen.getByTestId("value").textContent).toBe("");
  });

  it("ignores an answer that carries no valid key", async () => {
    uploadReply = { status: 201, body: { ok: true, media: { key: "../x" } } };
    render(<Harness />);
    await userEvent.setup({ delay: null }).upload(screen.getByLabelText(/^Logo/) as HTMLInputElement, png());
    await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
    expect(screen.getByTestId("value").textContent).toBe("");
  });
});
