// The photo taken at clock-in: a centred square, 480 x 480 JPEG, as a data URL (about
// 30-50 KB). Temporary files are deleted at once; the photo itself lives only in the
// queue until the server has it.
import type { CameraView } from 'expo-camera';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import { File } from 'expo-file-system';

const SIZE = 480;

function remove(uri: string | undefined) {
  if (!uri) return;
  try {
    new File(uri).delete();
  } catch {
    // already gone
  }
}

export async function takeFacePhoto(camera: CameraView | null): Promise<string> {
  if (!camera) throw new Error('camera not ready');
  const shot = await camera.takePictureAsync({ quality: 0.8, shutterSound: false });
  let saved: { uri: string; base64?: string } | undefined;
  try {
    const side = Math.min(shot.width, shot.height);
    const image = await ImageManipulator.manipulate(shot.uri)
      .crop({ originX: Math.round((shot.width - side) / 2), originY: Math.round((shot.height - side) / 2), width: side, height: side })
      .resize({ width: SIZE, height: SIZE })
      .renderAsync();
    saved = await image.saveAsync({ compress: 0.7, format: SaveFormat.JPEG, base64: true });
    if (!saved.base64) throw new Error('no image data');
    return `data:image/jpeg;base64,${saved.base64}`;
  } finally {
    remove(shot.uri);
    remove(saved?.uri);
  }
}
