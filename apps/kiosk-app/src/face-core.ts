// Face check: detect the face (YuNet), align it (5 landmarks) and turn it into a 128-number
// template (SFace). Shared, unchanged, by the kiosk tablet app (TFLite models, NHWC input)
// and the server's face service (ONNX models, NCHW input): both must produce the same
// template for the same photo, or a match on the tablet would not be one on the server.
//
// No dependencies: the caller decodes the JPEG into RGBA pixels and runs the models.
// Checked against OpenCV's FaceDetectorYN / FaceRecognizerSF by scripts/test-face.ts.

export interface Pixels {
  width: number;
  height: number;
  data: Uint8Array; // RGBA, row by row
}

export interface Face {
  box: [number, number, number, number]; // x, y, width, height on the 640 x 640 canvas
  landmarks: [number, number][]; // right eye, left eye, nose tip, right and left mouth corners
  score: number;
}

export type Layout = 'nhwc' | 'nchw';

/** Runs a model: one float input, outputs by name. */
export type RunModel = (input: Float32Array) => Promise<Record<string, Float32Array>>;

export const DETECTOR_SIZE = 640;
export const FACE_SIZE = 112;
/** SFace's same-person threshold on cosine similarity (OpenCV's recommended value). */
export const MATCH_THRESHOLD = 0.363;
const SCORE_THRESHOLD = 0.7;
const NMS_THRESHOLD = 0.3;
const MIN_FACE = 48; // px on the 640 canvas: smaller faces are too far away to compare

/** Bilinear sample of channel c at (x, y), black outside the image (for the alignment). */
function sample(img: Pixels, x: number, y: number, c: number): number {
  const { width: w, height: h, data } = img;
  const x0 = Math.floor(x);
  const y0 = Math.floor(y);
  const fx = x - x0;
  const fy = y - y0;
  const at = (xx: number, yy: number) => (xx < 0 || yy < 0 || xx >= w || yy >= h ? 0 : data[(yy * w + xx) * 4 + c]);
  const x1 = x0 + 1;
  const y1 = y0 + 1;
  return (at(x0, y0) * (1 - fx) + at(x1, y0) * fx) * (1 - fy) + (at(x0, y1) * (1 - fx) + at(x1, y1) * fx) * fy;
}

/**
 * The photo scaled to fit 640 x 640 and padded with black at the right and bottom: the
 * detector's input canvas. Returned as RGBA so the face can be cut out of it afterwards.
 */
export function toCanvas(img: Pixels): Pixels {
  const size = DETECTOR_SIZE;
  const scale = size / Math.max(img.width, img.height);
  const w = Math.round(img.width * scale);
  const h = Math.round(img.height * scale);
  // Bilinear (OpenCV INTER_LINEAR, edges clamped), with the source positions and weights of
  // each column and row worked out once: this runs on the tablet for every clock-in.
  const table = (n: number, srcN: number) => {
    const lo = new Int32Array(n);
    const hi = new Int32Array(n);
    const f = new Float32Array(n);
    const ratio = srcN / n;
    for (let i = 0; i < n; i++) {
      const p = Math.min(Math.max((i + 0.5) * ratio - 0.5, 0), srcN - 1);
      lo[i] = Math.floor(p);
      hi[i] = Math.min(lo[i] + 1, srcN - 1);
      f[i] = p - lo[i];
    }
    return { lo, hi, f };
  };
  const cx = table(w, img.width);
  const cy = table(h, img.height);
  const src = img.data;
  const rowBytes = img.width * 4;
  const out = new Uint8Array(size * size * 4);
  for (let y = 0; y < h; y++) {
    const r0 = cy.lo[y] * rowBytes;
    const r1 = cy.hi[y] * rowBytes;
    const fy = cy.f[y];
    for (let x = 0; x < w; x++) {
      const c0 = cx.lo[x] * 4;
      const c1 = cx.hi[x] * 4;
      const fx = cx.f[x];
      const o = (y * size + x) * 4;
      for (let c = 0; c < 3; c++) {
        const top = src[r0 + c0 + c] * (1 - fx) + src[r0 + c1 + c] * fx;
        const bottom = src[r1 + c0 + c] * (1 - fx) + src[r1 + c1 + c] * fx;
        out[o + c] = Math.round(top * (1 - fy) + bottom * fy);
      }
      out[o + 3] = 255;
    }
  }
  return { width: size, height: size, data: out };
}

/** Pixels as a float tensor: BGR for the detector, RGB for the recogniser; 0..255. */
export function tensor(img: Pixels, order: 'bgr' | 'rgb', layout: Layout): Float32Array {
  const { width: w, height: h, data } = img;
  const n = w * h;
  const out = new Float32Array(n * 3);
  const chans = order === 'bgr' ? [2, 1, 0] : [0, 1, 2];
  for (let i = 0; i < n; i++) {
    for (let k = 0; k < 3; k++) {
      const v = data[i * 4 + chans[k]];
      if (layout === 'nhwc') out[i * 3 + k] = v;
      else out[k * n + i] = v;
    }
  }
  return out;
}

function iou(a: Face, b: Face): number {
  const [ax, ay, aw, ah] = a.box;
  const [bx, by, bw, bh] = b.box;
  const ix = Math.max(0, Math.min(ax + aw, bx + bw) - Math.max(ax, bx));
  const iy = Math.max(0, Math.min(ay + ah, by + bh) - Math.max(ay, by));
  const inter = ix * iy;
  return inter / (aw * ah + bw * bh - inter);
}

/** YuNet's outputs to faces, best first (the decoding of OpenCV's FaceDetectorYN). */
export function decodeFaces(out: Record<string, Float32Array>): Face[] {
  const found: Face[] = [];
  for (const stride of [8, 16, 32]) {
    const cols = DETECTOR_SIZE / stride;
    const rows = DETECTOR_SIZE / stride;
    const cls = out[`cls_${stride}`];
    const obj = out[`obj_${stride}`];
    const bbox = out[`bbox_${stride}`];
    const kps = out[`kps_${stride}`];
    for (let r = 0; r < rows; r++) {
      for (let c = 0; c < cols; c++) {
        const i = r * cols + c;
        const score = Math.sqrt(Math.min(Math.max(cls[i], 0), 1) * Math.min(Math.max(obj[i], 0), 1));
        if (score < SCORE_THRESHOLD) continue;
        const cx = (c + bbox[i * 4]) * stride;
        const cy = (r + bbox[i * 4 + 1]) * stride;
        const w = Math.exp(bbox[i * 4 + 2]) * stride;
        const h = Math.exp(bbox[i * 4 + 3]) * stride;
        const landmarks: [number, number][] = [];
        for (let k = 0; k < 5; k++) landmarks.push([(kps[i * 10 + 2 * k] + c) * stride, (kps[i * 10 + 2 * k + 1] + r) * stride]);
        found.push({ box: [cx - w / 2, cy - h / 2, w, h], landmarks, score });
      }
    }
  }
  found.sort((a, b) => b.score - a.score);
  const kept: Face[] = [];
  for (const f of found) if (kept.every((k) => iou(k, f) <= NMS_THRESHOLD)) kept.push(f);
  return kept;
}

/** The face to compare: the largest one found, if it is big enough. */
export function mainFace(faces: Face[]): Face | null {
  const big = faces.filter((f) => Math.min(f.box[2], f.box[3]) >= MIN_FACE);
  if (big.length === 0) return null;
  return big.reduce((a, b) => (b.box[2] * b.box[3] > a.box[2] * a.box[3] ? b : a));
}

// Where SFace expects the 5 landmarks in its 112 x 112 input (ArcFace alignment).
const REFERENCE: [number, number][] = [
  [38.2946, 51.6963],
  [73.5318, 51.5014],
  [56.0252, 71.7366],
  [41.5493, 92.3655],
  [70.7299, 92.2041],
];

/**
 * The 112 x 112 face, rotated, scaled and moved so its landmarks sit where SFace expects
 * them: the least-squares similarity transform (as OpenCV's alignCrop), then bilinear
 * sampling with black outside the canvas.
 */
export function alignFace(canvas: Pixels, face: Face): Pixels {
  const src = face.landmarks;
  const n = src.length;
  const sm = [src.reduce((s, p) => s + p[0], 0) / n, src.reduce((s, p) => s + p[1], 0) / n];
  const dm = [REFERENCE.reduce((s, p) => s + p[0], 0) / n, REFERENCE.reduce((s, p) => s + p[1], 0) / n];
  let num_a = 0;
  let num_b = 0;
  let den = 0;
  for (let i = 0; i < n; i++) {
    const sx = src[i][0] - sm[0];
    const sy = src[i][1] - sm[1];
    const dx = REFERENCE[i][0] - dm[0];
    const dy = REFERENCE[i][1] - dm[1];
    num_a += sx * dx + sy * dy;
    num_b += sx * dy - sy * dx;
    den += sx * sx + sy * sy;
  }
  // dst = [a -b; b a] * src + t
  const a = num_a / den;
  const b = num_b / den;
  const tx = dm[0] - (a * sm[0] - b * sm[1]);
  const ty = dm[1] - (b * sm[0] + a * sm[1]);
  // Inverse, to find each output pixel's place on the canvas.
  const det = a * a + b * b;
  const ia = a / det;
  const ib = -b / det;
  const out = new Uint8Array(FACE_SIZE * FACE_SIZE * 4);
  for (let y = 0; y < FACE_SIZE; y++) {
    for (let x = 0; x < FACE_SIZE; x++) {
      const u = x - tx;
      const v = y - ty;
      const srcX = ia * u - ib * v;
      const srcY = ib * u + ia * v;
      const o = (y * FACE_SIZE + x) * 4;
      for (let c = 0; c < 3; c++) out[o + c] = Math.round(sample(canvas, srcX, srcY, c));
      out[o + 3] = 255;
    }
  }
  return { width: FACE_SIZE, height: FACE_SIZE, data: out };
}

/** Unit-length template, so comparing two is a dot product. */
export function normalise(v: Float32Array): Float32Array {
  let s = 0;
  for (const x of v) s += x * x;
  const n = Math.sqrt(s) || 1;
  return v.map((x) => x / n);
}

export function similarity(a: Float32Array, b: Float32Array): number {
  let s = 0;
  for (let i = 0; i < a.length; i++) s += a[i] * b[i];
  return s;
}

export type FaceTemplate = { template: Float32Array; face: Face } | { template: null; reason: 'no_face' };

/** Photo pixels to a face template, with the models supplied by the caller. */
export async function faceTemplate(img: Pixels, detect: RunModel, recognise: RunModel, layout: Layout): Promise<FaceTemplate> {
  const canvas = toCanvas(img);
  const face = mainFace(decodeFaces(await detect(tensor(canvas, 'bgr', layout))));
  if (!face) return { template: null, reason: 'no_face' };
  const aligned = alignFace(canvas, face);
  const out = await recognise(tensor(aligned, 'rgb', layout));
  return { template: normalise(out.fc1 ?? Object.values(out)[0]), face };
}

/** Templates travel as base64 of 128 little-endian float32 values. */
export function templateToBase64(t: Float32Array, btoaFn: (s: string) => string): string {
  const bytes = new Uint8Array(new Float32Array(t).buffer);
  let s = '';
  for (const byte of bytes) s += String.fromCharCode(byte);
  return btoaFn(s);
}

export function templateFromBase64(b64: string, atobFn: (s: string) => string): Float32Array {
  const s = atobFn(b64);
  const bytes = new Uint8Array(s.length);
  for (let i = 0; i < s.length; i++) bytes[i] = s.charCodeAt(i);
  return new Float32Array(bytes.buffer);
}
