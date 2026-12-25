"""SIG Workforce branding for the attendance application, from branding/workforce/sigworkforce.png.

Outputs:
- apps/attendance-web/public/sig-time-logo.png  web logo (header, sign-in, kiosk, printed card)
- apps/attendance-web/public/favicon.ico        browser tab icon (16-64 px)
- apps/attendance-api/resources/branding/sig-time-logo.png  logo on the Director / PS PDF
- apps/kiosk-app/assets/icon.png, splash-icon.png, sig-time-logo.png  kiosk tablet app
The SIG Trust wallet and verifier keep their own branding (scripts/build-branding.py).
Run with scripts/build-sigtime-branding.sh.
"""
from pathlib import Path

from PIL import Image, ImageChops

root = Path(__file__).resolve().parents[1]
logo = Image.open(root / 'branding/workforce/sigworkforce.png').convert('RGBA')
# Trim the white margin around the blue frame.
rgb = logo.convert('RGB')
box = ImageChops.difference(rgb, Image.new('RGB', rgb.size, (255, 255, 255))).point(lambda v: 255 if v > 24 else 0).getbbox()
logo = logo.crop(box) if box else logo


def square(size, padding=0.0, background=(255, 255, 255, 0)):
    canvas = Image.new('RGBA', (size, size), background)
    inner = int(size * (1 - 2 * padding))
    img = logo.copy()
    img.thumbnail((inner, inner), Image.LANCZOS)
    canvas.alpha_composite(img, ((size - img.width) // 2, (size - img.height) // 2))
    return canvas


web = root / 'apps/attendance-web/public'
square(256).save(web / 'sig-time-logo.png', optimize=True)
square(64).save(web / 'favicon.ico', sizes=[(16, 16), (32, 32), (48, 48), (64, 64)])
pdf = root / 'apps/attendance-api/resources/branding'
pdf.mkdir(parents=True, exist_ok=True)
square(160).convert('RGB').save(pdf / 'sig-time-logo.png', optimize=True)
kiosk = root / 'apps/kiosk-app/assets'
square(1024, 0.06, (255, 255, 255, 255)).convert('RGB').save(kiosk / 'icon.png', optimize=True)
square(1024, 0.2).save(kiosk / 'splash-icon.png', optimize=True)
square(512).save(kiosk / 'sig-time-logo.png', optimize=True)
print('SIG Workforce branding written')
