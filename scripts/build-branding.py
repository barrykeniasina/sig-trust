#!/usr/bin/env python3
"""Build SIG Trust branding assets from branding/sig-trust-1.png.

Run via scripts/build-branding.sh, which uses a throwaway container (no host Pillow):
  docker run --rm -v "$PWD/branding:/branding" -v "$PWD/deploy/branding:/out" \
    -v "$PWD/scripts/build-branding.py:/build.py:ro" python:3.12-slim \
    sh -c 'pip install -q pillow==11.0.0 && python -I /build.py'

Outputs (served by the gateway): web logo and favicons for the verifier UI, and
the issuer logo and credential-card background shown in Inji Wallet.
The card uses Solomon Islands flag colours as an abstract design; it is not the
national flag or coat of arms.
"""
from pathlib import Path

from PIL import Image, ImageDraw, ImageFilter, ImageFont

SRC = Path('/branding/sig-trust-1.png')
OUT = Path('/out')
NAVY, BLUE, YELLOW, GREEN = (11, 42, 94), (0, 92, 185), (252, 209, 22), (24, 132, 52)


def trimmed_logo():
    image = Image.open(SRC).convert('RGBA')
    alpha = image.getchannel('A').point(lambda a: 255 if a > 24 else 0)
    return image.crop(alpha.getbbox())


def fit(image, height):
    width = round(image.width * height / image.height)
    return image.resize((width, height), Image.LANCZOS)


def square(image, size, background=None, padding=0.08):
    canvas = Image.new('RGBA', (size, size), background or (0, 0, 0, 0))
    inner = round(size * (1 - 2 * padding))
    scaled = image.copy()
    scaled.thumbnail((inner, inner), Image.LANCZOS)
    canvas.alpha_composite(scaled, ((size - scaled.width) // 2, (size - scaled.height) // 2))
    return canvas


def card_background(width=1200, height=760):
    """White card: faint blue tint at the top, flag-colour sweep in the bottom-right corner."""
    card = Image.new('RGBA', (width, height), (255, 255, 255, 255))
    tint = Image.new('RGBA', (width, height), (0, 0, 0, 0))
    draw = ImageDraw.Draw(tint)
    for y in range(120):
        draw.line([(0, y), (width, y)], fill=(*BLUE, round(36 * (1 - y / 120))))
    card.alpha_composite(tint)
    draw = ImageDraw.Draw(card)
    x0, y0 = width * 0.70, height * 0.62  # sweep starts here; keeps the text area clear
    band = 0.045
    draw.polygon([(x0 + width * band * 2, height), (width, y0 + height * band * 2), (width, height)], fill=GREEN)
    draw.polygon([(x0 + width * band, height), (width, y0 + height * band),
                  (width, y0 + height * band * 2), (x0 + width * band * 2, height)], fill=YELLOW)
    draw.polygon([(x0, height), (width, y0), (width, y0 + height * band),
                  (x0 + width * band, height)], fill=BLUE)
    return card.filter(ImageFilter.SMOOTH).convert('RGB')


DENSITIES = {'mdpi': 1, 'hdpi': 1.5, 'xhdpi': 2, 'xxhdpi': 3, 'xxxhdpi': 4}


def wordmark(logo, width, height, title='SIG Trust', subtitle='Wallet'):
    """Shield plus two-line name on a transparent canvas."""
    canvas = Image.new('RGBA', (width, height), (0, 0, 0, 0))
    shield = fit(logo, round(height * 0.86))
    canvas.alpha_composite(shield, (0, (height - shield.height) // 2))
    draw = ImageDraw.Draw(canvas)
    x = shield.width + round(height * 0.12)
    big = ImageFont.load_default(size=round(height * 0.36))
    small = ImageFont.load_default(size=round(height * 0.26))
    draw.text((x, round(height * 0.14)), title, font=big, fill=NAVY)
    draw.text((x, round(height * 0.56)), subtitle, font=small, fill=GREEN)
    return canvas.crop(canvas.getchannel('A').getbbox())


def wallet_assets(logo):
    out = OUT / 'wallet'
    for density, scale in DENSITIES.items():
        folder = out / 'res' / f'mipmap-{density}'
        folder.mkdir(parents=True, exist_ok=True)
        icon = square(logo, round(48 * scale), (255, 255, 255, 255), padding=0.1)
        icon.save(folder / 'ic_launcher.webp', lossless=True)
        round_mask = Image.new('L', icon.size, 0)
        ImageDraw.Draw(round_mask).ellipse((0, 0, icon.width - 1, icon.height - 1), fill=255)
        rounded = Image.new('RGBA', icon.size, (0, 0, 0, 0))
        rounded.paste(square(logo, icon.width, (255, 255, 255, 255), padding=0.16), mask=round_mask)
        rounded.save(folder / 'ic_launcher_round.webp', lossless=True)
        # adaptive foreground: 108dp canvas, artwork inside the 66dp safe zone
        square(logo, round(108 * scale), padding=0.22).save(folder / 'ic_launcher_foreground.webp', lossless=True)
    home = Image.new('RGBA', (1243, 628), (0, 0, 0, 0))
    mark = wordmark(logo, 1243, 420)
    home.alpha_composite(mark, ((1243 - mark.width) // 2, (628 - mark.height) // 2))
    home.save(out / 'home-logo.png', optimize=True)
    square(logo, 128, padding=0.02).save(out / 'small-logo.png', optimize=True)
    splash = Image.new('RGBA', (1588, 1344), (255, 255, 255, 255))
    mark = wordmark(logo, 900, 300)
    splash.alpha_composite(mark, ((1588 - mark.width) // 2, (1344 - mark.height) // 2))
    splash.save(out / 'splash.png', optimize=True)
    square(logo, 1024, (255, 255, 255, 255), padding=0.1).save(out / 'icon-1024.png', optimize=True)


def main():
    logo = trimmed_logo()
    web, issuer = OUT / 'web', OUT / 'issuer'
    web.mkdir(parents=True, exist_ok=True)
    issuer.mkdir(parents=True, exist_ok=True)

    fit(logo, 160).save(web / 'sig-trust-logo.png', optimize=True)
    square(logo, 180, (255, 255, 255, 255)).save(web / 'favicon180.png', optimize=True)
    square(logo, 192).save(web / 'favicon192.png', optimize=True)
    square(logo, 512).save(web / 'favicon512.png', optimize=True)
    square(logo, 64, padding=0.02).save(web / 'favicon.ico', sizes=[(16, 16), (32, 32), (48, 48), (64, 64)])

    square(logo, 256, padding=0.04).save(issuer / 'sig-trust-logo.png', optimize=True)
    card_background().save(issuer / 'card-background.png', optimize=True)
    wallet_assets(logo)
    for path in sorted(p for p in OUT.rglob('*') if p.suffix in ('.png', '.webp', '.ico')):
        print(path.relative_to(OUT), Image.open(path).size, path.stat().st_size)


if __name__ == '__main__':
    main()
