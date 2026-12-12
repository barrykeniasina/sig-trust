/**
 * Shrinks a photo or scan before upload: PNG and JPG only, at most `maxSide` pixels on the
 * longer side, saved as JPEG. Slow connections send far less; the server checks and shrinks again.
 */
export const DOCUMENT_TYPES = ['image/png', 'image/jpeg'];

export async function shrinkImage(file: File, maxSide = 1600, quality = 0.8): Promise<File> {
  if (!DOCUMENT_TYPES.includes(file.type)) {
    throw new Error(`${file.name}: only PNG and JPG images are allowed.`);
  }
  let bitmap: ImageBitmap;
  try {
    // Respect the camera's rotation, so the page is upright.
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    throw new Error(`${file.name}: the image could not be read.`);
  }
  const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(bitmap.height * scale));
  const context = canvas.getContext('2d');
  if (!context) throw new Error('This browser cannot shrink images.');
  context.fillStyle = '#fff'; // transparent PNG areas become white
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close();
  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
  if (!blob) throw new Error(`${file.name}: the image could not be shrunk.`);
  const name = file.name.replace(/\.(png|jpe?g)$/i, '') + '.jpg';
  return new File([blob], name, { type: 'image/jpeg' });
}

export function kilobytes(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(2)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
