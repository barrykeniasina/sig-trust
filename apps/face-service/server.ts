// Internal face service for the attendance API (compose network only, no published port).
//
//   POST /template   body: the photo as JPEG bytes, at most 2 MB
//                    -> { face: true, template: "<base64 128 x float32>", score, box, landmarks, model }
//                    -> { face: false, model }  when no usable face is found
//   GET  /healthz
//
// The template is what the kiosk tablet app computes from its own photo (same face-core.ts,
// TFLite models converted from these ONNX models and checked against them).
import http from 'node:http';
import jpeg from 'jpeg-js';
import * as ort from 'onnxruntime-node';
import { faceTemplate, templateToBase64, type RunModel } from './face-core.ts';

export const MODEL = 'yunet-2023mar+sface-2021dec';
const MAX_BYTES = 2 * 1024 * 1024;

async function load(path: string, inputName: string, dims: number[]): Promise<RunModel> {
  const session = await ort.InferenceSession.create(path, { intraOpNumThreads: 2 });
  return async (input) => {
    const out = await session.run({ [inputName]: new ort.Tensor('float32', input, dims) });
    return Object.fromEntries(Object.entries(out).map(([k, v]) => [k, v.data as Float32Array]));
  };
}

const detect = await load('/models/yunet.onnx', 'input', [1, 3, 640, 640]);
const recognise = await load('/models/sface.onnx', 'data', [1, 3, 112, 112]);

function reply(res: http.ServerResponse, status: number, body: unknown) {
  res.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
  res.end(JSON.stringify(body));
}

http
  .createServer((req, res) => {
    if (req.method === 'GET' && req.url === '/healthz') return reply(res, 200, { ok: true, model: MODEL });
    if (req.method !== 'POST' || req.url !== '/template') return reply(res, 404, { error: 'NOT_FOUND' });
    const chunks: Buffer[] = [];
    let size = 0;
    req.on('data', (c: Buffer) => {
      size += c.length;
      if (size > MAX_BYTES) {
        reply(res, 413, { error: 'TOO_LARGE' });
        req.destroy();
      } else chunks.push(c);
    });
    req.on('end', async () => {
      if (res.headersSent) return;
      try {
        const img = jpeg.decode(Buffer.concat(chunks), { useTArray: true, formatAsRGBA: true, maxMemoryUsageInMB: 64 });
        const t = await faceTemplate({ width: img.width, height: img.height, data: img.data }, detect, recognise, 'nchw');
        if (!t.template) return reply(res, 200, { face: false, model: MODEL });
        reply(res, 200, {
          face: true,
          template: templateToBase64(t.template, (s) => Buffer.from(s, 'binary').toString('base64')),
          score: Math.round(t.face.score * 1000) / 1000,
          box: t.face.box.map((v) => Math.round(v)),
          // Right eye, left eye, nose tip, right and left mouth corner (the person's own sides), on the
          // 640 x 640 canvas: the web clock-in checks the head turn from them (1.1.25).
          landmarks: t.face.landmarks.map(([x, y]) => [Math.round(x * 10) / 10, Math.round(y * 10) / 10]),
          model: MODEL,
        });
      } catch {
        // Not a JPEG we can read: same answer as a photo without a face.
        reply(res, 422, { error: 'IMAGE_INVALID' });
      }
    });
  })
  .listen(8080, () => console.log(`face service listening on 8080 (${MODEL})`));
