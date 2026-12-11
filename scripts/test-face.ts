// Checks the shared face pipeline (apps/kiosk-app/src/face-core.ts) against OpenCV's own
// FaceDetectorYN + FaceRecognizerSF results saved by deploy/face-models/convert.py.
// Run by scripts/test-face.sh inside the face-service image (ONNX Runtime, same models).
import fs from 'node:fs';
import jpeg from 'jpeg-js';
import * as ort from 'onnxruntime-node';
import {
  MATCH_THRESHOLD, alignFace, decodeFaces, faceTemplate, mainFace, normalise, similarity, templateFromBase64, templateToBase64, tensor,
  type RunModel,
} from './face-core.ts';

const reference = JSON.parse(fs.readFileSync('/test/reference.json', 'utf8'));
let failures = 0;
const check = (name: string, ok: boolean, detail = '') => {
  console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` — ${detail}` : ''}`);
  if (!ok) failures++;
};

async function load(path: string, input: string, dims: number[]): Promise<RunModel> {
  const s = await ort.InferenceSession.create(path);
  return async (x) => Object.fromEntries(Object.entries(await s.run({ [input]: new ort.Tensor('float32', x, dims) })).map(([k, v]) => [k, v.data as Float32Array]));
}
const detect = await load('/models/yunet.onnx', 'input', [1, 3, 640, 640]);
const recognise = await load('/models/sface.onnx', 'data', [1, 3, 112, 112]);
const decode = (file: string) => {
  const img = jpeg.decode(fs.readFileSync(file), { useTArray: true, formatAsRGBA: true });
  return { width: img.width, height: img.height, data: img.data };
};

// 1. On OpenCV's own 640 x 640 canvas (identical pixels): the detection decoding, the
//    alignment and the template must match OpenCV almost exactly.
for (const [name, ref] of Object.entries<any>(reference.images)) {
  const bgr = fs.readFileSync(`/test/${name}.canvas.bgr`);
  const data = new Uint8Array(640 * 640 * 4);
  for (let i = 0; i < 640 * 640; i++) {
    data[i * 4] = bgr[i * 3 + 2];
    data[i * 4 + 1] = bgr[i * 3 + 1];
    data[i * 4 + 2] = bgr[i * 3];
    data[i * 4 + 3] = 255;
  }
  const canvas = { width: 640, height: 640, data };
  const face = mainFace(decodeFaces(await detect(tensor(canvas, 'bgr', 'nchw'))));
  if (!face) {
    check(`${name} (OpenCV canvas): a face is found`, false);
    continue;
  }
  const off = Math.max(...[...face.box, ...face.landmarks.flat()].map((v, i) => Math.abs(v - ref.face[i])));
  check(`${name} (OpenCV canvas): box and landmarks equal OpenCV's (within 0.1 px)`, off <= 0.1, `${off.toFixed(4)} px`);
  const t = normalise((await recognise(tensor(alignFace(canvas, face), 'rgb', 'nchw'))).fc1);
  const cv = Float32Array.from(ref.feature as number[]);
  const cos = similarity(t, normalise(cv));
  check(`${name} (OpenCV canvas): template equals OpenCV's (cosine >= 0.999)`, cos >= 0.999, cos.toFixed(5));
}

// 2. From the JPEG, end to end, as on the tablet and the server (jpeg-js decoding).
const templates: Record<string, Float32Array> = {};
for (const [name, ref] of Object.entries<any>(reference.images)) {
  const t = await faceTemplate(decode(`/test/${name}`), detect, recognise, 'nchw');
  check(`${name}: a face is found`, !!t.template);
  if (!t.template) continue;
  templates[name] = t.template;
  const [x, y, w, h] = t.face.box;
  const off = Math.max(Math.abs(x - ref.face[0]), Math.abs(y - ref.face[1]), Math.abs(w - ref.face[2]), Math.abs(h - ref.face[3]));
  // Tolerances relative to the face: jpeg-js (used by both the tablet and the server) and
  // OpenCV's libjpeg decode colours slightly differently.
  const tol = Math.max(3, 0.05 * ref.face[2]);
  check(`${name}: face box matches OpenCV's (within 5% of the face)`, off <= tol, `${off.toFixed(2)} px of ${ref.face[2].toFixed(0)}`);
  const lm = t.face.landmarks.flat();
  const lmOff = Math.max(...lm.map((v, i) => Math.abs(v - ref.face[4 + i])));
  check(`${name}: landmarks match OpenCV's (within 5% of the face)`, lmOff <= tol, `${lmOff.toFixed(2)} px`);
  const cvFeature = Float32Array.from(ref.feature as number[]);
  let n = 0;
  for (const v of cvFeature) n += v * v;
  const cos = similarity(t.template, cvFeature.map((v) => v / Math.sqrt(n)));
  // Not 1.0 (decoders, rounding), but far above the 0.363 same-person threshold.
  check(`${name}: template matches OpenCV's (cosine >= 0.95)`, cos >= 0.95, cos.toFixed(4));
  const b64 = templateToBase64(t.template, (s) => Buffer.from(s, 'binary').toString('base64'));
  const back = templateFromBase64(b64, (s) => Buffer.from(s, 'base64').toString('binary'));
  check(`${name}: template survives base64 (${b64.length} characters)`, similarity(back, t.template) > 0.99999);
}

const names = Object.keys(templates);
if (names.length >= 2) {
  const s = similarity(templates[names[0]], templates[names[1]]);
  check(`two different people do not match (${s.toFixed(3)} < ${MATCH_THRESHOLD})`, s < MATCH_THRESHOLD);
}
// Same person, different photo: the first image shifted, scaled and brightened.
const first = names[0];
if (first) {
  const img = decode(`/test/${first}`);
  const w2 = Math.round(img.width * 1.25);
  const h2 = Math.round(img.height * 1.25);
  const big = new Uint8Array(w2 * h2 * 4);
  for (let y = 0; y < h2; y++) {
    for (let x = 0; x < w2; x++) {
      const sx = Math.min(img.width - 1, Math.floor((x - 40) / 1.1));
      const sy = Math.min(img.height - 1, Math.floor((y - 20) / 1.1));
      const o = (y * w2 + x) * 4;
      if (sx < 0 || sy < 0) { big[o + 3] = 255; continue; }
      const i = (sy * img.width + sx) * 4;
      for (let c = 0; c < 3; c++) big[o + c] = Math.min(255, img.data[i + c] * 1.15 + 10);
      big[o + 3] = 255;
    }
  }
  const t = await faceTemplate({ width: w2, height: h2, data: big }, detect, recognise, 'nchw');
  const s = t.template ? similarity(t.template, templates[first]) : 0;
  check(`same person, moved, scaled and brighter, matches (${s.toFixed(3)} >= ${MATCH_THRESHOLD})`, s >= MATCH_THRESHOLD);
}
// A face too far from the camera (too small to compare) gives no template.
if (fs.existsSync('/test/far.jpeg')) {
  check('a face too far away gives no template', !(await faceTemplate(decode('/test/far.jpeg'), detect, recognise, 'nchw')).template);
}
// No face: a plain grey image.
const grey = { width: 480, height: 480, data: new Uint8Array(480 * 480 * 4).fill(128) };
check('a photo without a face gives no template', !(await faceTemplate(grey, detect, recognise, 'nchw')).template);

console.log();
console.log(failures ? `${failures} check(s) failed` : 'All checks passed');
process.exit(failures ? 1 : 0);
