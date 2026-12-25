#!/usr/bin/env python3
"""
Generates resources/css/icons-<style>.css, the theme-specific icon stylesheets of the
Reminders module, plus (with --preview) a PNG contact sheet to eyeball them.

    python3 tools/build-icons.py [--fa PATH_TO_FONTAWESOME_FREE_SVGS_SOLID] [--preview out.png]

The stylesheets are generated files: the module does not need Python at run time. Run this
only to change the artwork.

Artwork
  * "art" styles (webtrees, rural, colors, clouds, xenea): original drawings made here,
    painted in the palette and finish of each theme's own menu icons (glossy 50px for
    webtrees, 35px parchment for Rural, flat 40px for Colors, framed 22px tiles for Clouds,
    bevelled 28px tiles for Xenea).
  * "mono" styles (primer, argon, svajana, plain): Font Awesome Free 6 glyphs (solid), drawn through
    a CSS mask in the colour of the surrounding text, so each theme's own colours, hover and
    dark/light variants apply. Font Awesome Free icons: CC BY 4.0, https://fontawesome.com/license/free
"""
import argparse
import math
import os
import re
import sys
import urllib.parse

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, '..', 'resources', 'css')

ICONS = ['menu', 'birthday', 'wedding', 'bell', 'bell-off', 'settings']

# --------------------------------------------------------------------------- palettes
PALETTES = {
    # glossy, bluish: the original webtrees theme
    'webtrees': dict(page='#ffffff', page2='#dfe6f2', pageStroke='#5b6f93', head='#2c4f8c', head2='#1b3567',
                     headStroke='#13264a', ring='#c9d2e3', ink='#35507f', gold='#f6c445', gold2='#c98a10',
                     goldStroke='#8a5a07', cake='#f3d9a4', cake2='#d9a864', cakeStroke='#8c6330',
                     frost='#fff7ea', flame='#ff9d1c', red='#d6262c', gem='#7fc4ff', gray='#b9c1cc',
                     gray2='#7d8794', gloss=True, shadow=True, stroke=1.6),
    # parchment and bronze: the Rural theme
    'rural': dict(page='#f6edd2', page2='#dccb9b', pageStroke='#7a6334', head='#7d5a2b', head2='#573c18',
                  headStroke='#3b2810', ring='#d8c595', ink='#6b5329', gold='#e3b23c', gold2='#a8741b',
                  goldStroke='#6b4710', cake='#e8cf94', cake2='#b9904a', cakeStroke='#6e4c1c',
                  frost='#fff3d6', flame='#e8761a', red='#a8321f', gem='#8fb59a', gray='#b3aa94',
                  gray2='#7d745e', gloss=True, shadow=True, stroke=1.6),
    # softer and flatter: the Colors theme
    'colors': dict(page='#ffffff', page2='#e9ecf1', pageStroke='#8a93a3', head='#3c6fb4', head2='#2c5591',
                   headStroke='#244675', ring='#cfd5df', ink='#47608a', gold='#f4c13a', gold2='#d89a12',
                   goldStroke='#97660a', cake='#f6dcae', cake2='#e2b274', cakeStroke='#98703a',
                   frost='#ffffff', flame='#ff9a1f', red='#d92d32', gem='#8ccbff', gray='#c2c8d2',
                   gray2='#8b93a1', gloss=False, shadow=True, stroke=1.5),
    # the little framed tiles of Clouds and Xenea carry a simpler drawing
    'clouds': dict(page='#ffffff', page2='#e4ecff', pageStroke='#2a4aa0', head='#2a4aa0', head2='#1b3580',
                   headStroke='#16296b', ring='#b9c7ee', ink='#2a4aa0', gold='#ffc93a', gold2='#e59a0b',
                   goldStroke='#8f5b05', cake='#ffe3b0', cake2='#f0b866', cakeStroke='#8a5a1c',
                   frost='#ffffff', flame='#ff8f1a', red='#d3262c', gem='#69b6ff', gray='#b4bccb',
                   gray2='#7a8497', gloss=False, shadow=False, stroke=2.2),
    'xenea': dict(page='#ffffff', page2='#e3e3e3', pageStroke='#303030', head='#4a5f86', head2='#34476a',
                  headStroke='#1d2a43', ring='#c8c8c8', ink='#34476a', gold='#f4c230', gold2='#d28f0a',
                  goldStroke='#6f4903', cake='#f4d7a0', cake2='#d9a35a', cakeStroke='#6e4a1a',
                  frost='#ffffff', flame='#ff9317', red='#cf2a2a', gem='#7bbcf5', gray='#bdbdbd',
                  gray2='#737373', gloss=False, shadow=False, stroke=2.2),
}

# style -> (palette, menu icon pixel size, in-page tile?, tile kind)
ART = {
    'webtrees': dict(pal='webtrees', menu=50, tile=None),
    'rural':    dict(pal='rural',    menu=35, tile=None),
    'colors':   dict(pal='colors',   menu=40, tile=None),
    'clouds':   dict(pal='clouds',   menu=22, tile='clouds'),
    'xenea':    dict(pal='xenea',    menu=28, tile='xenea'),
}


def fmt(v):
    return ('%.2f' % v).rstrip('0').rstrip('.')


# --------------------------------------------------------------------------- drawing
class Art:
    """Draws the icons in a 64x64 box with a palette."""

    def __init__(self, p):
        self.p = p
        self.defs = []

    def grad(self, gid, c1, c2, vertical=True):
        x2, y2 = ('0', '1') if vertical else ('1', '0')
        self.defs.append('<linearGradient id="%s" x1="0" y1="0" x2="%s" y2="%s"><stop offset="0" stop-color="%s"/>'
                         '<stop offset="1" stop-color="%s"/></linearGradient>' % (gid, x2, y2, c1, c2))
        return 'url(#%s)' % gid

    def paint(self, gid, c1, c2):
        return self.grad(gid, c1, c2) if self.p['gloss'] else c1

    def shadow(self, d, dx=1.5, dy=2.5):
        if not self.p['shadow']:
            return ''
        return '<g transform="translate(%s %s)" fill="#000" opacity=".22">%s</g>' % (fmt(dx), fmt(dy), d)

    # ---- pieces
    def bell_shape(self, cx, cy, s):
        """Bell outline path, centred on (cx, cy), width ~ 28*s."""
        pts = ('M0,-15 c-1.9,0 -3.3,1.4 -3.3,3.2 v0.8 c-5.9,1.5 -9.4,6.4 -9.4,12.6 v6.2 l-3.6,4.6 c-0.6,0.8 -0.1,1.9 0.9,1.9 '
               'h31.0 c1,0 1.5,-1.1 0.9,-1.9 l-3.6,-4.6 v-6.2 c0,-6.2 -3.5,-11.1 -9.4,-12.6 v-0.8 c0,-1.8 -1.4,-3.2 -3.3,-3.2z')
        return '<g transform="translate(%s %s) scale(%s)">%s</g>' % (fmt(cx), fmt(cy), fmt(s), '<path d="%s"/>' % pts)

    def bell(self, cx, cy, s, uid='b'):
        p = self.p
        fill = self.paint('g' + uid, p['gold'], p['gold2'])
        clap = '<circle cx="0" cy="19.4" r="3.6"/>'
        out = ''
        if p['shadow']:
            out += ('<g transform="translate(%s %s) scale(%s)" fill="#000" opacity=".22" transform-origin="0 0"><path d="%s"/>%s</g>'
                    % (fmt(cx + 1.2), fmt(cy + 2), fmt(s), self._bell_d(), clap))
        out += ('<g transform="translate(%s %s) scale(%s)" fill="%s" stroke="%s" stroke-width="%s" stroke-linejoin="round">'
                '<path d="%s"/>%s</g>' % (fmt(cx), fmt(cy), fmt(s), fill, p['goldStroke'],
                                          fmt(p['stroke'] / s * 0.75), self._bell_d(), clap))
        if p['gloss']:
            out += ('<g transform="translate(%s %s) scale(%s)"><path d="M-7.6,-1 c0.6,-4.8 3.2,-8 7.2,-9" fill="none" '
                    'stroke="#fff" stroke-opacity=".7" stroke-width="2.4" stroke-linecap="round"/></g>' % (fmt(cx), fmt(cy), fmt(s)))
        return out

    @staticmethod
    def _bell_d():
        return ('M0,-15 c-1.9,0 -3.3,1.4 -3.3,3.2 v0.8 c-5.9,1.5 -9.4,6.4 -9.4,12.6 v6.2 l-3.6,4.6 c-0.6,0.8 -0.1,1.9 0.9,1.9 '
                'h31.0 c1,0 1.5,-1.1 0.9,-1.9 l-3.6,-4.6 v-6.2 c0,-6.2 -3.5,-11.1 -9.4,-12.6 v-0.8 c0,-1.8 -1.4,-3.2 -3.3,-3.2z')

    # ---- icons
    def menu(self):
        p = self.p
        sw = p['stroke']
        body = ''
        page = self.paint('pg', p['page'], p['page2'])
        head = self.paint('hd', p['head'], p['head2'])
        rect = '<rect x="5" y="10" width="46" height="46" rx="5"/>'
        body += self.shadow(rect, 1.5, 2.5)
        body += '<rect x="5" y="10" width="46" height="46" rx="5" fill="%s" stroke="%s" stroke-width="%s"/>' % (page, p['pageStroke'], fmt(sw))
        body += ('<path d="M5,15 a5,5 0 0 1 5,-5 h36 a5,5 0 0 1 5,5 v8 h-46z" fill="%s" stroke="%s" stroke-width="%s" stroke-linejoin="round"/>'
                 % (head, p['headStroke'], fmt(sw)))
        for x in (16, 40):
            body += ('<rect x="%d" y="5" width="5" height="12" rx="2.5" fill="%s" stroke="%s" stroke-width="%s"/>'
                     % (x, p['ring'], p['headStroke'], fmt(sw * 0.8)))
        # day grid
        for r in range(3):
            for c in range(4):
                x = 11 + c * 9.5
                y = 28 + r * 8.6
                if r == 2 and c >= 2:
                    continue
                body += '<rect x="%s" y="%s" width="6" height="5" rx="1" fill="%s" opacity=".55"/>' % (fmt(x), fmt(y), p['ink'])
        body += self.bell(46, 43, 0.74, 'm')
        # red notification dot
        body += '<circle cx="53.5" cy="31" r="5" fill="%s" stroke="%s" stroke-width="1.2"/>' % (p['red'], '#fff')
        return body

    def birthday(self):
        p = self.p
        sw = p['stroke']
        b = ''
        t1 = self.paint('c1', p['cake'], p['cake2'])
        t2 = self.paint('c2', p['cake'], p['cake2'])
        b += self.shadow('<rect x="8" y="38" width="48" height="19" rx="4"/><rect x="15" y="25" width="34" height="14" rx="3"/>')
        b += '<rect x="8" y="38" width="48" height="19" rx="4" fill="%s" stroke="%s" stroke-width="%s"/>' % (t1, p['cakeStroke'], fmt(sw))
        b += '<rect x="15" y="25" width="34" height="14" rx="3" fill="%s" stroke="%s" stroke-width="%s"/>' % (t2, p['cakeStroke'], fmt(sw))
        # frosting drips
        b += ('<path d="M8,42 q4,-6 8,0 t8,0 t8,0 t8,0 t8,0 t8,0 v-4 a4,4 0 0 0 -4,-4 h-32 a4,4 0 0 0 -4,4z" fill="%s" stroke="%s" '
              'stroke-width="%s" stroke-linejoin="round"/>' % (p['frost'], p['cakeStroke'], fmt(sw * 0.8)))
        b += ('<path d="M15,29 q3.4,-5 6.8,0 t6.8,0 t6.8,0 t6.8,0 v-1 a3,3 0 0 0 -3,-3 h-21 a3,3 0 0 0 -3,3z" fill="%s" stroke="%s" '
              'stroke-width="%s" stroke-linejoin="round"/>' % (p['frost'], p['cakeStroke'], fmt(sw * 0.8)))
        for x, col in ((17, p['red']), (30, p['gem']), (43, p['gold'])):
            b += '<circle cx="%d" cy="49" r="2.3" fill="%s"/>' % (x, col)
        b += '<rect x="30" y="13" width="4.4" height="12" rx="1.4" fill="%s" stroke="%s" stroke-width="%s"/>' % (p['red'], p['cakeStroke'], fmt(sw * 0.7))
        b += '<path d="M32.2,5 c3.4,3.4 3.9,6.4 0,8.4 c-3.9,-2 -3.4,-5 0,-8.4z" fill="%s" stroke="%s" stroke-width="%s"/>' % (p['flame'], p['goldStroke'], fmt(sw * 0.6))
        return b

    def wedding(self):
        p = self.p
        sw = p['stroke']
        b = ''
        g1 = self.paint('r1', p['gold'], p['gold2'])
        for cx, cy in ((24, 40), (41, 40)):
            if p['shadow']:
                b += '<circle cx="%d" cy="%d" r="14" fill="none" stroke="#000" stroke-opacity=".22" stroke-width="6.4" transform="translate(1.2 2)"/>' % (cx, cy)
        b += '<circle cx="24" cy="40" r="14" fill="none" stroke="%s" stroke-width="7"/>' % p['goldStroke']
        b += '<circle cx="24" cy="40" r="14" fill="none" stroke="%s" stroke-width="4.4"/>' % g1
        # the second ring passes in front of the first at the bottom, behind at the top
        b += '<circle cx="41" cy="40" r="14" fill="none" stroke="%s" stroke-width="7"/>' % p['goldStroke']
        b += '<circle cx="41" cy="40" r="14" fill="none" stroke="%s" stroke-width="4.4"/>' % g1
        b += '<path d="M31,28.6 A14,14 0 0 1 34,26.5" fill="none" stroke="%s" stroke-width="7"/>' % p['goldStroke']
        b += '<path d="M31,28.6 A14,14 0 0 1 34,26.5" fill="none" stroke="%s" stroke-width="4.4"/>' % g1
        if p['gloss']:
            b += '<path d="M14,34 A12,12 0 0 1 22,27" fill="none" stroke="#fff" stroke-opacity=".75" stroke-width="2" stroke-linecap="round"/>'
        gem = self.paint('gm', '#ffffff', p['gem'])
        b += ('<path d="M41,11 l7,-4 l7,4 l-7,13 z" fill="%s" stroke="%s" stroke-width="%s" stroke-linejoin="round" transform="translate(-7 0)"/>'
              % (gem, p['ink'], fmt(sw * 0.8)))
        b += '<path d="M34,11 h14 M41,7 l0,0" stroke="%s" stroke-width="%s" opacity=".5"/>' % (p['ink'], fmt(sw * 0.5))
        return b

    def bell_icon(self):
        return self.bell(32, 31, 1.45, 'x')

    def bell_off(self):
        p = self.p
        b = self.bell(32, 31, 1.45, 'y')
        # grey it out and slash it
        b = ('<g opacity=".55">%s</g>' % b)
        b += '<path d="M10,8 L54,56" stroke="#fff" stroke-width="9" stroke-linecap="round"/>'
        b += '<path d="M10,8 L54,56" stroke="%s" stroke-width="5" stroke-linecap="round"/>' % p['red']
        return b

    def settings(self):
        p = self.p
        sw = p['stroke']
        cx = cy = 32
        pts = []
        teeth = 8
        for i in range(teeth * 4):
            a = (i / (teeth * 4)) * 2 * math.pi - math.pi / (teeth * 4) * 1.5
            seg = i % 4
            r = 27 if seg in (1, 2) else 19.5
            pts.append((cx + r * math.cos(a), cy + r * math.sin(a)))
        d = 'M' + ' L'.join('%s,%s' % (fmt(x), fmt(y)) for x, y in pts) + 'z'
        fill = self.paint('ge', p['gray'], p['gray2'])
        b = self.shadow('<path d="%s"/>' % d)
        b += '<path d="%s" fill="%s" stroke="%s" stroke-width="%s" stroke-linejoin="round"/>' % (d, fill, p['ink'], fmt(sw))
        b += '<circle cx="32" cy="32" r="8.5" fill="%s" stroke="%s" stroke-width="%s"/>' % ('#fff', p['ink'], fmt(sw))
        return b

    def draw(self, name):
        fn = {'menu': self.menu, 'birthday': self.birthday, 'wedding': self.wedding, 'bell': self.bell_icon,
              'bell-off': self.bell_off, 'settings': self.settings}[name]
        self.defs = []
        inner = fn()
        return ('<defs>%s</defs>%s' % (''.join(self.defs), inner)) if self.defs else inner


def tile_wrap(kind, p, inner):
    """Put a 64x64 drawing on a framed tile (Clouds: blue frame; Xenea: grey bevel)."""
    if kind == 'clouds':
        bg = ('<defs><linearGradient id="tb" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/>'
              '<stop offset="1" stop-color="#cfdcff"/></linearGradient></defs>'
              '<rect x="2" y="2" width="60" height="60" rx="4" fill="url(#tb)" stroke="#1d3a94" stroke-width="4"/>')
    else:
        bg = ('<defs><linearGradient id="tb" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fbfbfb"/>'
              '<stop offset="1" stop-color="#bdbdbd"/></linearGradient></defs>'
              '<rect x="2.5" y="2.5" width="59" height="59" rx="7" fill="url(#tb)" stroke="#000" stroke-width="4"/>'
              '<path d="M8,6 H56" stroke="#fff" stroke-width="2.4" stroke-linecap="round" opacity=".9"/>')
    return bg + '<g transform="translate(10 10) scale(.69)">%s</g>' % inner


def svg_doc(inner, size):
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="%s" height="%s" viewBox="0 0 64 64">%s</svg>'
            % (size, size, inner))


def data_uri(svg):
    svg = re.sub(r'>\s+<', '><', svg.strip())
    return 'data:image/svg+xml,' + urllib.parse.quote(svg, safe="/:=,;()' ")


def art_svg(style, icon, size):
    cfg = ART[style]
    art = Art(PALETTES[cfg['pal']])
    inner = art.draw(icon)
    if cfg['tile']:
        inner = tile_wrap(cfg['tile'], PALETTES[cfg['pal']], inner)
    return svg_doc(inner, size)


# --------------------------------------------------------------------------- mono (Font Awesome)
MONO_FA = {'menu': 'bell', 'birthday': 'cake-candles', 'wedding': 'ring', 'bell': 'bell', 'bell-off': 'bell-slash',
           'settings': 'gear'}


def load_fa(path):
    out = {}
    for icon, fa in MONO_FA.items():
        f = os.path.join(path, fa + '.svg')
        s = open(f, encoding='utf-8').read()
        vb = re.search(r'viewBox="([^"]+)"', s).group(1)
        d = re.search(r'<path d="([^"]+)"', s).group(1)
        out[icon] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s"><path d="%s"/></svg>' % (vb, d)
    # Font Awesome Free only has a single band ("ring"); two interlocked wedding rings and a gem are drawn here.
    # One path with the even-odd rule: where the two rings overlap the fill flips, which reads as "linked".
    out['wedding'] = ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
                      '<path fill-rule="evenodd" d="M24,22a17,17 0 1 0 0.01,0zM24,28.5a10.5,10.5 0 1 1 -0.01,0z'
                      'M40,22a17,17 0 1 0 0.01,0zM40,28.5a10.5,10.5 0 1 1 -0.01,0z"/>'
                      '<path d="M40,2l8,7l-8,12l-8,-12z"/></svg>')
    return out


# --------------------------------------------------------------------------- line icons (Farbwelten)
# Outline icons in the stroke style of the Farbwelten theme's own menu icons: 24x24 box, 1.7 wide round strokes.
LINE = {
    'menu': '<path d="M6.2 17v-5.8a5.8 5.8 0 0 1 11.6 0V17l1.7 2.3h-15z"/><path d="M12 3.2V5M9.8 21a2.2 2.2 0 0 0 4.4 0"/>',
    'bell': '<path d="M6.2 17v-5.8a5.8 5.8 0 0 1 11.6 0V17l1.7 2.3h-15z"/><path d="M12 3.2V5M9.8 21a2.2 2.2 0 0 0 4.4 0"/>',
    'bell-off': '<path d="M6.2 17v-5.8a5.8 5.8 0 0 1 11.6 0V17l1.7 2.3h-15z"/><path d="M12 3.2V5M9.8 21a2.2 2.2 0 0 0 4.4 0M3.5 3.5l17 17" stroke-linecap="round"/>',
    'birthday': '<rect x="3.5" y="12" width="17" height="8.5" rx="1.6"/><path d="M3.5 16.2c1.9 1.7 3.4 1.7 4.2 0s2.2-1.7 4.3 0 3.6 1.7 4.3 0 2.2-1.7 4.2 0M8 12V9M12 12V8.5M16 12V9"/>'
                ' <path d="M12 3.2c1 1 1 1.9 0 2.6-1-.7-1-1.6 0-2.6zM8 4.6c.7.7.7 1.3 0 1.8-.7-.5-.7-1.1 0-1.8zM16 4.6c.7.7.7 1.3 0 1.8-.7-.5-.7-1.1 0-1.8z"/>',
    'wedding': '<circle cx="8.8" cy="15" r="5.2"/><circle cx="15.2" cy="15" r="5.2"/><path d="M12 2.6l2.3 2.4-2.3 3.4L9.7 5z"/>',
    'settings': '<path d="M19.22,10.93 L21.59,12.47 L21.31,14.33 L18.60,15.12 L17.86,16.35 L18.45,19.11 L16.94,20.23 L14.46,18.87 L13.07,19.22 L11.53,21.59 L9.67,21.31 L8.88,18.60 L7.65,17.86 L4.89,18.45 L3.77,16.94 L5.13,14.46 L4.78,13.07 L2.41,11.53 L2.69,9.67 L5.40,8.88 L6.14,7.65 L5.55,4.89 L7.06,3.77 L9.54,5.13 L10.93,4.78 L12.47,2.41 L14.33,2.69 L15.12,5.40 L16.35,6.14 L19.11,5.55 L20.23,7.06 L18.87,9.54z"/><circle cx="12" cy="12" r="2.9"/>',
}


def line_svgs():
    return {k: ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="1.7" '
                'stroke-linecap="round" stroke-linejoin="round">%s</svg>' % v) for k, v in LINE.items()}


# Svajana: the bell of its menu entry (the theme draws its own menu icons with a Font Awesome font).
SVAJANA_BELL = ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 512"><path d="M224 0c-17.7 0-32 14.3-32 32V51.2C119 66 64 130.6 64 208v18.8c0 47-17.3 92.4-48.5 127.6l-7.4 8.3c-8.4 9.4-10.4 22.9-5.3 34.4S19.4 416 32 416H416c12.6 0 24-7.4 29.2-18.9s3.1-25-5.3-34.4l-7.4-8.3C401.3 319.2 384 273.9 384 226.8V208c0-77.4-55-142-128-156.8V32c0-17.7-14.3-32-32-32zm45.3 493.3c12-12 18.7-28.3 18.7-45.3H224 160c0 17 6.7 33.3 18.7 45.3s28.3 18.7 45.3 18.7s33.3-6.7 45.3-18.7z"/></svg>')


# --------------------------------------------------------------------------- CSS
BASE_ICON_CSS = """/* In-page icons of the Reminders module. The element holds a plain-text fallback
   (an emoji) that is pushed out of the box once this stylesheet draws the icon. */
.mt-rem-i{display:inline-block;box-sizing:border-box;width:%(w)s;height:%(w)s;vertical-align:%(va)s;overflow:hidden;
white-space:nowrap;text-indent:300%%;line-height:1;background-repeat:no-repeat;background-position:center;background-size:contain}
"""


def css_art(style):
    cfg = ART[style]
    tile = cfg['tile']
    w = '1.45em' if tile else '1.3em'
    va = '-.4em' if tile else '-.3em'
    out = ['/* Reminders module - icons in the style of the "%s" theme. Generated by tools/build-icons.py. */' % style]
    out.append(BASE_ICON_CSS % dict(w=w, va=va))
    for icon in ICONS[1:]:
        out.append('.mt-rem-i-%s{background-image:url("%s")}' % (icon, data_uri(art_svg(style, icon, 64))))
    size = cfg['menu']
    out.append('\n/* Top menu entry, drawn like the theme draws its own menu icons (%dpx). */' % size)
    out.append('.menu-reminders .nav-link:before{content:url("%s")}' % data_uri(art_svg(style, 'menu', size)))
    return '\n'.join(out) + '\n'


def mono_rules(fa, selector_menu):
    out = []
    for icon in ICONS[1:]:
        u = data_uri(fa[icon])
        out.append('.mt-rem-i-%s{background-color:currentColor;-webkit-mask:url("%s") center/contain no-repeat;'
                   'mask:url("%s") center/contain no-repeat}' % (icon, u, u))
    return out


def css_mono(style, fa):
    line = style == 'farbwelten'
    if line:
        fa = line_svgs()
    out = ['/* Reminders module - icons for the "%s" theme: %s, coloured like the surrounding text.\n'
           '   Generated by tools/build-icons.py.%s */' % (style, 'outline icons in the theme\'s own stroke style' if line else 'Font Awesome Free 6 glyphs',
                                                   '' if line else ' Font Awesome Free icons: CC BY 4.0, https://fontawesome.com/license/free')]
    out.append(BASE_ICON_CSS % dict(w='1.1em', va='-.15em'))
    out += mono_rules(fa, None)
    menu = data_uri(fa['menu'])
    mask = '-webkit-mask:url("%s") center/contain no-repeat;mask:url("%s") center/contain no-repeat' % (menu, menu)
    if style == 'primer':
        out.append('\n/* Primer draws its menu icons with Font Awesome in .nav-link::before from 992px up. */')
        out.append('@media (min-width:992px){.nav-item.menu-reminders>.nav-link::before{content:"";display:inline-block;'
                   'width:var(--base-size-16,16px);height:var(--base-size-16,16px);margin-right:5px;vertical-align:-.125em;'
                   'background-color:var(--fgColor-muted,currentColor);%s}}' % mask)
    elif style == 'farbwelten':
        out.append('\n/* Farbwelten: 20px outline icons in the palette accent colour, drawn through a mask like its own menu icons. */')
        out.append('.wt-genealogy-menu .menu-reminders > .nav-link::before{content:"" !important;display:inline-block;flex:0 0 auto;'
                   'width:20px;height:20px;margin-right:.4rem;vertical-align:-.3em;background-color:var(--fa-header-accent,currentColor);%s}' % mask)
    elif style == 'easytree':
        out.append('\n/* EasyTree (JustLight) has no menu icons: a small glyph in the colour of the label. */')
        out.append('.menu-reminders > .nav-link::before{content:"";display:inline-block;width:1em;height:1em;margin-right:.4em;'
                   'vertical-align:-.125em;background-color:currentColor;%s}' % mask)
    elif style == 'svajana':
        bell = data_uri(SVAJANA_BELL)
        out.append('\n/* Svajana: a glyph before the label, like its own items. No colour is set here: currentColor follows the\n'
                   '   theme\'s colours (transparent and sticky header, hover, mobile drawer). content:"" is required. */')
        out.append('body .nav-item.menu-reminders > .nav-link::before{content:"";display:inline-block;width:.875em;height:1em;'
                   'margin-right:5px;vertical-align:-.125em;background-color:currentColor;'
                   '-webkit-mask:url("%s") center/contain no-repeat;mask:url("%s") center/contain no-repeat}' % (bell, bell))
    elif style == 'ktheme':
        out.append('\n/* K-Theme: 30px glyph above the label, in the link colour (it uses Font Awesome glyphs for its own items). */')
        out.append('.k-nav .menu-reminders > a::before{content:"";display:block;width:30px;height:30px;margin-bottom:.15rem;'
                   'background-color:currentColor;%s}' % mask)
    elif style == 'argon':
        out.append('\n/* ArgonLight puts a 1em white icon in .nav-link:before (its own rules draw it as a background-image). */')
        out.append('body>header .wt-primary-navigation .menu-reminders .nav-link:before{background-color:currentColor;%s}' % mask)
    return '\n'.join(out) + '\n'


# --------------------------------------------------------------------------- preview
def preview(path, fa):
    import cairosvg
    from PIL import Image, ImageDraw
    cols = ICONS
    styles = list(ART)
    cell = 96
    sheet = Image.new('RGB', (cell * (len(cols) + 1), cell * (len(styles) + 1)), (255, 255, 255))
    d = ImageDraw.Draw(sheet)
    for j, icon in enumerate(cols):
        d.text((cell * (j + 1) + 6, 4), icon, fill=(0, 0, 0))
    import io
    for i, st in enumerate(styles):
        d.text((4, cell * (i + 1) + 40), st, fill=(0, 0, 0))
        for j, icon in enumerate(cols):
            size = ART[st]['menu'] if icon == 'menu' else 64
            svg = art_svg(st, icon, size)
            png = cairosvg.svg2png(bytestring=svg.encode(), scale=(2 if size < 40 else 1))
            im = Image.open(io.BytesIO(png)).convert('RGBA')
            sheet.paste(im, (cell * (j + 1) + (cell - im.size[0]) // 2, cell * (i + 1) + (cell - im.size[1]) // 2), im)
    if fa:
        row = Image.new('RGB', (cell * (len(cols) + 1), cell), (255, 255, 255))
        d2 = ImageDraw.Draw(row)
        d2.text((4, 40), 'mono (FA)', fill=(0, 0, 0))
        for j, icon in enumerate(cols):
            png = cairosvg.svg2png(bytestring=fa[icon].replace('<path', '<path fill="#555"').encode(), output_width=48, output_height=48)
            im = Image.open(io.BytesIO(png)).convert('RGBA')
            row.paste(im, (cell * (j + 1) + 24, 24), im)
        row2 = Image.new('RGB', (cell * (len(cols) + 1), cell), (255, 255, 255))
        ImageDraw.Draw(row2).text((4, 40), 'line (Farbwelten)', fill=(0, 0, 0))
        for j, icon in enumerate(cols):
            png = cairosvg.svg2png(bytestring=line_svgs()[icon].replace('#000', '#1e3a5f').encode(), output_width=48, output_height=48)
            im = Image.open(io.BytesIO(png)).convert('RGBA')
            row2.paste(im, (cell * (j + 1) + 24, 24), im)
        s2 = Image.new('RGB', (sheet.size[0], sheet.size[1] + cell * 2), (255, 255, 255))
        s2.paste(sheet, (0, 0))
        s2.paste(row, (0, sheet.size[1]))
        s2.paste(row2, (0, sheet.size[1] + cell))
        sheet = s2
    sheet.save(path)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--fa', default=os.environ.get('FA_SVGS', '/tmp/fa/package/svgs/solid'))
    ap.add_argument('--preview')
    ap.add_argument('--no-write', action='store_true')
    a = ap.parse_args()
    fa = load_fa(a.fa) if os.path.isdir(a.fa) else None
    if fa is None:
        print('Font Awesome SVGs not found (%s): mono styles skipped' % a.fa, file=sys.stderr)
    os.makedirs(OUT, exist_ok=True)
    files = {}
    for st in ART:
        files['icons-%s.css' % st] = css_art(st)
    if fa:
        for st in ('primer', 'argon', 'plain', 'easytree', 'ktheme', 'farbwelten', 'svajana'):
            files['icons-%s.css' % st] = css_mono(st, fa)
    if not a.no_write:
        for name, text in files.items():
            with open(os.path.join(OUT, name), 'w', encoding='utf-8', newline='\n') as fh:
                fh.write(text)
            print('wrote', name, len(text), 'bytes')
    if a.preview:
        preview(a.preview, fa)


if __name__ == '__main__':
    main()
