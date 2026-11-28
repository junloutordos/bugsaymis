#!/usr/bin/env python3
"""Generate the installable-app icons from public/images/atlas-mark.png. Run once after the mark changes.

The mark is centred optically: its square top-right corner and tail pull the eye right, so it sits
3% of its own width left of the geometric centre. Bump ?v= in public/manifest.json and app.blade.php
after regenerating (static files are cached for 30 days). Needs Pillow.
"""
import math
from pathlib import Path

from PIL import Image, ImageDraw

PUBLIC = Path(__file__).resolve().parent.parent / 'public'
LEFT_SHIFT = 0.03
WHITE = (255, 255, 255, 255)


def square_icon(mark, size, logo_ratio):
    logo = round(size * logo_ratio)
    canvas = Image.new('RGBA', (size, size), WHITE)
    offset = (size - logo) // 2
    canvas.alpha_composite(mark.resize((logo, logo), Image.LANCZOS), (offset - round(logo * LEFT_SHIFT), offset))
    return canvas


def rounded(icon, radius_ratio=112 / 512):
    size = icon.width
    mask = Image.new('L', (size * 4, size * 4), 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, size * 4 - 1, size * 4 - 1), radius_ratio * size * 4, fill=255)
    icon.putalpha(mask.resize((size, size), Image.LANCZOS))
    return icon


def assert_inside_safe_zone(icon):
    centre = (icon.width - 1) / 2
    pixels = icon.load()
    farthest = max(
        math.hypot(x - centre, y - centre)
        for y in range(icon.height)
        for x in range(icon.width)
        if min(pixels[x, y][:3]) < 245
    )
    assert farthest <= 0.4 * icon.width, f'logo reaches {farthest:.1f}px, safe radius is {0.4 * icon.width:.1f}px'
    print(f'maskable {icon.width}: logo reaches {farthest:.1f}px of {0.4 * icon.width:.1f}px safe radius')


def main():
    mark = Image.open(PUBLIC / 'images' / 'atlas-mark.png').convert('RGBA')
    mark = mark.crop(mark.getbbox())
    out = PUBLIC / 'images' / 'pwa'
    out.mkdir(exist_ok=True)
    for size in (192, 512):
        rounded(square_icon(mark, size, 0.625)).save(out / f'icon-{size}.png')
        maskable = square_icon(mark, size, 0.56)
        assert_inside_safe_zone(maskable)
        maskable.convert('RGB').save(out / f'maskable-{size}.png')
    # Apple applies its own corner mask, so this one is full-bleed.
    square_icon(mark, 180, 0.625).convert('RGB').save(PUBLIC / 'apple-touch-icon.png')


if __name__ == '__main__':
    main()
