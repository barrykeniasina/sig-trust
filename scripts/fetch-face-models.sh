#!/usr/bin/env bash
# Download the face models (OpenCV Zoo, pinned by SHA-256), convert them to TFLite for the
# kiosk tablet app and check the conversion. Output in .local/face-models/out; the build of
# the face service and of the kiosk APK copy the models from there.
#
#   YuNet 2023mar (face detection)    MIT          https://github.com/opencv/opencv_zoo
#   SFace 2021dec (face recognition)  Apache-2.0   https://github.com/opencv/opencv_zoo
#
# Test images (.local/face-test/*.jpg) are only used to check the conversion: OpenCV's sample
# images are downloaded if the folder is empty.
set -euo pipefail
cd "$(dirname "$0")/.."
dir=.local/face-models
mkdir -p "$dir" .local/face-test

fetch() { # file url sha256
  if [[ ! -f "$dir/$1" ]] || ! echo "$3  $dir/$1" | sha256sum -c --status; then
    curl -fsSL --retry 3 -o "$dir/$1" "$2"
  fi
  echo "$3  $dir/$1" | sha256sum -c --quiet
}
zoo=https://github.com/opencv/opencv_zoo/raw/main/models
fetch face_detection_yunet_2023mar.onnx "$zoo/face_detection_yunet/face_detection_yunet_2023mar.onnx" \
  8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4
fetch face_recognition_sface_2021dec.onnx "$zoo/face_recognition_sface/face_recognition_sface_2021dec.onnx" \
  0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79

docker build -q -t sig-face-convert:1 -f deploy/face-models/Dockerfile.convert deploy/face-models >/dev/null

if ! ls .local/face-test/*.jpg >/dev/null 2>&1; then
  # Two different people; messi5's face is small (far from the camera): kept whole as
  # far.jpeg (must give no template) and cropped close as messi-face.jpg.
  base=https://raw.githubusercontent.com/opencv/opencv/4.x/samples/data
  curl -fsSL -o .local/face-test/lena.jpg "$base/lena.jpg"
  curl -fsSL -o .local/face-test/far.jpeg "$base/messi5.jpg"
  docker run --rm -v "$PWD/.local/face-test:/t" sig-face-convert:1 python -c \
    "import cv2; cv2.imwrite('/t/messi-face.jpg', cv2.resize(cv2.imread('/t/far.jpeg')[42:182, 172:312], (480, 480)), [cv2.IMWRITE_JPEG_QUALITY, 90])"
fi

docker run --rm -v "$PWD/$dir:/work" -v "$PWD/.local/face-test:/work/test:ro" \
  -v "$PWD/deploy/face-models/convert.py:/convert.py:ro" sig-face-convert:1 python /convert.py
