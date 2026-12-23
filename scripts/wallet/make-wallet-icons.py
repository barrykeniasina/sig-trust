#!/usr/bin/env python3
"""Make the SIG Identity wallet artwork from one square logo (rounded square on white).

Usage (needs Pillow; e.g. in Docker):
  docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/w" -v /usr/share/fonts:/fonts:ro -w /w python:3.12-slim \
    sh -c 'pip install -q --target /tmp/p pillow && PYTHONPATH=/tmp/p python3 scripts/wallet/make-wallet-icons.py branding/sig-identity.png deploy/branding/wallet'

Writes into the branding folder that apply-sig-branding.py reads:
  res/mipmap-*/ic_launcher.webp            legacy launcher icon (logo, transparent corners)
  res/mipmap-*/ic_launcher_round.webp      round launcher icon (logo on a white circle)
  res/mipmap-*/ic_launcher_foreground.webp adaptive icon foreground (108 dp, white background in the app)
  icon-1024.png                            store icon (opaque)
  small-logo.png                           small in-app logo, 128 px
  home-logo.png                            header / welcome logo, tightly cropped, 400 px
  splash.png                               splash screen, 1200 x 1350 (the app's 400 x 450 box), logo and
                                           "For Solomon Islands Government staff"
"""
import sys
from pathlib import Path

from PIL import Image, ImageChops, ImageDraw, ImageFont

DENSITIES = {'mdpi': 1, 'hdpi': 1.5, 'xhdpi': 2, 'xxhdpi': 3, 'xxxhdpi': 4}
WHITE = (255, 255, 255, 255)


def crop_logo(src: Image.Image) -> Image.Image:
    """Crop to the rounded square and make everything outside it transparent."""
    rgb = src.convert('RGB')
    # Non-white pixels: the border and the lettering.
    diff = ImageChops.difference(rgb, Image.new('RGB', rgb.size, (255, 255, 255))).convert('L')
    box = diff.point(lambda v: 255 if v > 40 else 0).getbbox()
    if not box:
        raise SystemExit('no logo found in the image')
    logo = src.convert('RGBA').crop(box)
    side = max(logo.size)
    square = Image.new('RGBA', (side, side), WHITE)
    square.paste(logo, ((side - logo.width) // 2, (side - logo.height) // 2))
    # Rounded-square mask, drawn 4x larger for smooth edges. The corner radius is measured
    # from the image: the first border pixel on the top row from the left.
    radius = corner_radius(diff.crop(box), side)
    big = side * 4
    mask = Image.new('L', (big, big), 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, big - 1, big - 1), radius=radius * 4, fill=255)
    mask = mask.resize((side, side), Image.LANCZOS)
    square.putalpha(ImageChops.multiply(square.getchannel('A'), mask))
    return square


def corner_radius(diff: Image.Image, side: int) -> int:
    w, h = diff.size
    px = diff.load()
    row = max(1, h // 200)  # a little below the top edge
    for x in range(w):
        if px[x, row] > 40:
            # The arc reaches the top edge at x = radius (roughly); keep a sane range.
            return int(min(max(x * 1.05, side * 0.08), side * 0.3))
    return int(side * 0.18)


def small(img: Image.Image) -> Image.Image:
    """Palette PNG: the logo has two colours plus their soft edges."""
    return img.quantize(colors=64, method=Image.Quantize.FASTOCTREE, dither=Image.Dither.NONE)


def fit(logo: Image.Image, size: int) -> Image.Image:
    return logo.resize((size, size), Image.LANCZOS)


def on_canvas(logo: Image.Image, canvas: int, logo_side: int, background=(0, 0, 0, 0)) -> Image.Image:
    out = Image.new('RGBA', (canvas, canvas), background)
    small = fit(logo, logo_side)
    off = (canvas - logo_side) // 2
    out.alpha_composite(small, (off, off))
    return out


def round_icon(logo: Image.Image, size: int) -> Image.Image:
    big = size * 4
    circle = Image.new('L', (big, big), 0)
    ImageDraw.Draw(circle).ellipse((0, 0, big - 1, big - 1), fill=255)
    circle = circle.resize((size, size), Image.LANCZOS)
    out = Image.new('RGBA', (size, size), WHITE)
    # The rounded square's corners reach 0.6325 of its side from the centre: keep them
    # inside the circle with a small margin.
    side = int(size * 0.76)
    out.alpha_composite(fit(logo, side), ((size - side) // 2, (size - side) // 2))
    out.putalpha(circle)
    return out


TAGLINE = ('For Solomon Islands', 'Government staff')
NAVY = (2, 22, 56, 255)  # the logo's lettering
FONTS = ('/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
         '/fonts/truetype/liberation/LiberationSans-Bold.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf')


def make_splash(logo: Image.Image) -> Image.Image:
    """The app stretches the splash into a 400 x 450 dp box (screens/SplashScreen.tsx), so the
    picture has that shape (3x). The logo, then the tagline on two lines, centred; the text
    stays within the middle 320 dp so narrow phones do not cut it off."""
    font_path = next((f for f in FONTS if Path(f).exists()), None)
    if not font_path:
        raise SystemExit('no bold font found: mount /usr/share/fonts at /fonts')
    font = ImageFont.truetype(font_path, 50)
    width, height, side, gap, line = 1200, 1350, 540, 56, 64
    splash = Image.new('RGBA', (width, height), WHITE)
    top = (height - (side + gap + line * len(TAGLINE))) // 2
    splash.alpha_composite(fit(logo, side), ((width - side) // 2, top))
    draw = ImageDraw.Draw(splash)
    y = top + side + gap
    for text in TAGLINE:
        w = draw.textlength(text, font=font)
        if w > 960:
            raise SystemExit(f'tagline line too wide for narrow phones: {text!r}')
        draw.text(((width - w) / 2, y), text, font=font, fill=NAVY)
        y += line
    return splash.convert('RGB')


def main(src_path: Path, out: Path):
    logo = crop_logo(Image.open(src_path))
    for name, scale in DENSITIES.items():
        folder = out / 'res' / f'mipmap-{name}'
        folder.mkdir(parents=True, exist_ok=True)
        legacy = round(48 * scale)
        # Legacy icon: the logo fills 46 of 48 dp (Android keeps a 1 dp margin).
        on_canvas(logo, legacy, round(46 * scale)).save(folder / 'ic_launcher.webp', 'WEBP', quality=95, method=6)
        round_icon(logo, legacy).save(folder / 'ic_launcher_round.webp', 'WEBP', quality=95, method=6)
        # Adaptive foreground: 108 dp canvas, shown through a mask of up to 72 dp. A 56 dp
        # rounded square keeps its corners (0.6325 x 56 = 35.4 dp from the centre) inside the
        # 72 dp circle, and the lettering inside the 66 dp safe zone.
        fg = round(108 * scale)
        on_canvas(logo, fg, round(56 * scale)).save(folder / 'ic_launcher_foreground.webp', 'WEBP', quality=95, method=6)

    store = Image.new('RGBA', (1024, 1024), WHITE)
    store.alpha_composite(fit(logo, 1024))
    store.convert('RGB').save(out / 'icon-1024.png', optimize=True)
    # In-app logos are embedded in the app's code (as SVG with a PNG inside): few colours,
    # and no larger than the biggest use (welcome screen, 100 dp x 4 = 400 px).
    small(fit(logo, 128)).save(out / 'small-logo.png', optimize=True)
    small(fit(logo, 400)).save(out / 'home-logo.png', optimize=True)

    make_splash(logo).save(out / 'splash.png', optimize=True)
    print(f'made the wallet artwork in {out} from {src_path} (logo {logo.width} px)')


if __name__ == '__main__':
    main(Path(sys.argv[1]), Path(sys.argv[2]))
