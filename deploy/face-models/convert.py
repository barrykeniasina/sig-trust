"""Convert the face models to TFLite for the kiosk tablet app and check them.

Run with scripts/fetch-face-models.sh (it downloads the ONNX models, pinned by SHA-256,
then runs this in the sig-face-convert image). Writes to /work/out:

  yunet.tflite   face detector (YuNet 2023mar, MIT), input 1x640x640x3 BGR 0..255
  sface.tflite   face recogniser (SFace 2021dec, Apache-2.0), input 1x112x112x3 RGB 0..255
  sface.onnx     SFace with its weights folded into the graph (for ONNX Runtime)
  reference.json OpenCV's own detection and features for the sample images, to test the
                 TypeScript pipeline (apps/kiosk-app/src/face-core.ts) against

Checks: each TFLite output matches ONNX Runtime; ONNX Runtime on our preprocessing matches
OpenCV's FaceRecognizerSF.feature (so the input layout and colour order are right).
"""
import glob
import json
import os
import shutil
import subprocess
import sys

import cv2
import numpy as np
import onnx
import onnxruntime as ort
from ai_edge_litert.interpreter import Interpreter
from onnxsim import simplify

W = '/work'
OUT = f'{W}/out'
YUNET = f'{W}/face_detection_yunet_2023mar.onnx'
SFACE = f'{W}/face_recognition_sface_2021dec.onnx'
failures = []


def check(name, ok, detail=''):
    print(('PASS ' if ok else 'FAIL ') + name + (f' — {detail}' if detail else ''))
    if not ok:
        failures.append(name)


def tflite_run(path, nhwc):
    it = Interpreter(model_path=path)
    it.allocate_tensors()
    it.set_tensor(it.get_input_details()[0]['index'], nhwc)
    it.invoke()
    return {d['name']: it.get_tensor(d['index']) for d in it.get_output_details()}, it


def convert(onnx_path, name):
    tmp = f'{OUT}/tf-{name}'
    subprocess.run(['onnx2tf', '-i', onnx_path, '-o', tmp, '-n'], check=True, stdout=subprocess.DEVNULL)
    produced = glob.glob(f'{tmp}/*_float32.tflite')
    assert produced, f'no float32 tflite for {name}'
    shutil.copy(produced[0], f'{OUT}/{name}.tflite')
    shutil.rmtree(tmp)
    return f'{OUT}/{name}.tflite'


def main():
    os.makedirs(OUT, exist_ok=True)

    # SFace was exported with its weights as graph inputs; fold them in.
    model = onnx.load(SFACE)
    inits = {i.name for i in model.graph.initializer}
    keep = [i for i in model.graph.input if i.name not in inits]
    del model.graph.input[:]
    model.graph.input.extend(keep)
    model, ok = simplify(model)
    check('SFace simplified', ok)
    onnx.save(model, f'{OUT}/sface.onnx')
    shutil.copy(YUNET, f'{OUT}/yunet.onnx')

    yunet_tfl = convert(f'{OUT}/yunet.onnx', 'yunet')
    sface_tfl = convert(f'{OUT}/sface.onnx', 'sface')

    det = cv2.FaceDetectorYN.create(YUNET, '', (640, 640), 0.7, 0.3, 50)
    rec = cv2.FaceRecognizerSF.create(SFACE, '')
    ysess = ort.InferenceSession(f'{OUT}/yunet.onnx')
    ssess = ort.InferenceSession(f'{OUT}/sface.onnx')
    reference = {'images': {}}

    for path in sorted(glob.glob(f'{W}/test/*.jpg')):
        key = os.path.basename(path)
        img = cv2.imread(path)
        # Same as face-core.ts: scaled to fit 640 x 640, padded with black at the right/bottom.
        scale = 640 / max(img.shape[:2])
        w, h = round(img.shape[1] * scale), round(img.shape[0] * scale)
        sq = np.zeros((640, 640, 3), np.uint8)
        sq[:h, :w] = cv2.resize(img, (w, h), interpolation=cv2.INTER_LINEAR)
        # The exact canvas, so the TypeScript pipeline can be checked on identical pixels.
        sq.tofile(f'{OUT}/{key}.canvas.bgr')

        # Detector: ONNX Runtime vs TFLite on identical input.
        nchw = sq.astype(np.float32).transpose(2, 0, 1)[None]
        onnx_out = dict(zip([o.name for o in ysess.get_outputs()], ysess.run(None, {'input': nchw})))
        tfl_out, it = tflite_run(yunet_tfl, sq.astype(np.float32)[None])
        worst = 0.0
        for n, v in onnx_out.items():
            match = [t for t in tfl_out.values() if t.shape == v.shape and np.abs(t - v).max() < 1e-2]
            check(f'{key}: YuNet TFLite output {n} matches ONNX', bool(match))
            if match:
                worst = max(worst, float(min(np.abs(t - v).max() for t in match)))
        print(f'     largest YuNet difference {worst:.2e}')

        _, faces = det.detect(sq)
        if faces is None:
            check(f'{key}: OpenCV finds a face', False)
            continue
        face = faces[0]
        aligned = rec.alignCrop(sq, face)
        cv_feat = rec.feature(aligned).flatten()
        rgb = cv2.cvtColor(aligned, cv2.COLOR_BGR2RGB).astype(np.float32)
        ort_feat = ssess.run(None, {ssess.get_inputs()[0].name: rgb.transpose(2, 0, 1)[None]})[0].flatten()
        tfl_feat = list(tflite_run(sface_tfl, rgb[None])[0].values())[0].flatten()
        cos = lambda a, b: float(np.dot(a, b) / (np.linalg.norm(a) * np.linalg.norm(b)))
        check(f'{key}: SFace ONNX Runtime matches OpenCV (cosine {cos(cv_feat, ort_feat):.6f})', cos(cv_feat, ort_feat) > 0.9999)
        check(f'{key}: SFace TFLite matches ONNX Runtime (cosine {cos(tfl_feat, ort_feat):.6f})', cos(tfl_feat, ort_feat) > 0.9999)
        reference['images'][key] = {
            'face': [float(x) for x in face[:14]],  # x, y, w, h, 5 landmarks (x, y), score
            'aligned_mean': float(aligned.mean()),
            'feature': [float(x) for x in cv_feat],
        }

    keys = list(reference['images'])
    if len(keys) >= 2:
        a, b = (np.array(reference['images'][k]['feature']) for k in keys[:2])
        reference['different_people_cosine'] = float(np.dot(a, b) / (np.linalg.norm(a) * np.linalg.norm(b)))
        print(f'     cosine between {keys[0]} and {keys[1]}: {reference["different_people_cosine"]:.3f} (same person >= 0.363)')
    with open(f'{OUT}/reference.json', 'w') as f:
        json.dump(reference, f)
    for name in ('yunet.tflite', 'sface.tflite', 'sface.onnx', 'yunet.onnx'):
        print(f'     {name}: {os.path.getsize(f"{OUT}/{name}") / 1e6:.1f} MB')
    print()
    print('All checks passed' if not failures else f'{len(failures)} check(s) failed')
    sys.exit(1 if failures else 0)


if __name__ == '__main__':
    main()
