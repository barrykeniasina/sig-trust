// Face check on the tablet: the clock-in photo against the face template of the card
// holder (from the trust list, so it works offline). Same code as the server's face
// service (face-core.ts); the models are the TFLite versions of the server's ONNX models,
// checked equal by scripts/fetch-face-models.sh.
import { Asset } from 'expo-asset';
import jpeg from 'jpeg-js';
import { loadTensorflowModel, type TensorflowModel } from 'react-native-fast-tflite';
import { MATCH_THRESHOLD, faceTemplate, similarity, templateFromBase64, type RunModel } from './face-core';
import type { TrustList } from './card';

export type FaceResult = 'not_checked' | 'match' | 'no_match' | 'no_face';

let models: Promise<{ detect: RunModel; recognise: RunModel }> | null = null;

function runner(model: TensorflowModel): RunModel {
  const names = model.outputs.map((o) => o.name);
  return async (input) => {
    const out = await model.run([input.buffer as ArrayBuffer]);
    return Object.fromEntries(out.map((buf, i) => [names[i], new Float32Array(buf)]));
  };
}

/**
 * A bundled model as a file:// URL. In a release APK a bundled asset is an Android resource
 * name, which fast-tflite (it reads URLs) cannot open: expo-asset copies it to the app's
 * cache first (once).
 */
async function modelUrl(module: number): Promise<string> {
  const asset = await Asset.fromModule(module).downloadAsync();
  if (!asset.localUri) throw new Error('face model not available');
  return asset.localUri;
}

/** Load both models once (about a second); call early so the first clock-in is quick. */
export function loadFaceModels() {
  models ??= Promise.all([
    modelUrl(require('../assets/models/yunet.tflite')).then((url) => loadTensorflowModel({ url }, [])),
    modelUrl(require('../assets/models/sface.tflite')).then((url) => loadTensorflowModel({ url }, [])),
  ]).then(([d, r]) => ({ detect: runner(d), recognise: runner(r) }));
  models.catch(() => {
    models = null; // try again next time
  });
  return models;
}

function base64ToBytes(b64: string): Uint8Array {
  const s = atob(b64);
  const bytes = new Uint8Array(s.length);
  for (let i = 0; i < s.length; i++) bytes[i] = s.charCodeAt(i);
  return bytes;
}

/**
 * Compare the photo (JPEG data URL) with the employee's template. not_checked when there is
 * no template for them on this tablet (no approved photo with a usable face, or the trust
 * list is older than their card).
 */
export async function checkFace(photo: string, employeeId: string, trust: TrustList | null): Promise<{ result: FaceResult; score: number | null }> {
  const reference = trust?.faces?.[employeeId];
  if (!reference) return { result: 'not_checked', score: null };
  const { detect, recognise } = await loadFaceModels();
  const img = jpeg.decode(base64ToBytes(photo.slice(photo.indexOf(',') + 1)), { useTArray: true, formatAsRGBA: true });
  const t = await faceTemplate({ width: img.width, height: img.height, data: img.data }, detect, recognise, 'nhwc');
  if (!t.template) return { result: 'no_face', score: null };
  const score = Math.round(similarity(t.template, templateFromBase64(reference, atob)) * 10000) / 10000;
  return { result: score >= (trust?.face_threshold ?? MATCH_THRESHOLD) ? 'match' : 'no_match', score };
}
