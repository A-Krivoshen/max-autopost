#!/usr/bin/env python3
"""Build the WordPress.org package.

Source of truth stays in the repository root (GitHub release, with the
GitHub updater). This script writes a clean plugin into
build/wporg/krivoshein-autopost-for-max/ and zips it for the directory review.

The directory slug starts with the author name. A name that starts with
"max" is the messenger's trademark, and a generic name like "Autopost"
is rejected under the directory naming rule.
"""

from __future__ import annotations

import re
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SLUG = "krivoshein-autopost-for-max"
DEST_ROOT = ROOT / "build" / "wporg"
DEST = DEST_ROOT / SLUG
README = ROOT / "wporg" / "readme.txt"
LICENSE = ROOT / "wporg" / "license.txt"

FORBIDDEN = (
    "Update URI:",
    "plugin-update-checker",
    "class-krv-max-github-updater",
    "init_update_checker",
    "UPDATE_REPO_URL",
    "firstvds.ru",
    "yandex.ru/maps",
    "prays-list",
    "from=1168822",
)


def fail(message: str) -> None:
    print(f"build-wporg: {message}", file=sys.stderr)
    sys.exit(1)


def replace_once(text: str, old: str, new: str, label: str) -> str:
    count = text.count(old)
    if count != 1:
        fail(f"{label}: expected 1 match, found {count}")
    return text.replace(old, new, 1)


def plugin_version(source: str) -> str:
    match = re.search(r"^\s*\*\s*Version:\s*(\S+)\s*$", source, re.M)
    if not match:
        fail("plugin header has no Version")
    const = re.search(r"private const VERSION = '([^']+)';", source)
    if not const or const.group(1) != match.group(1):
        fail("header Version and VERSION constant differ")
    return match.group(1)


def readme_stable_tag() -> str:
    text = README.read_text(encoding="utf-8")
    match = re.search(r"^Stable tag:\s*(\S+)\s*$", text, re.M)
    if not match:
        fail("wporg/readme.txt has no Stable tag")
    return match.group(1)


def patch_plugin(source: str, version: str) -> str:
    header = f"""<?php
/**
 * Plugin Name: Krivoshein Autopost for MAX
 * Plugin URI: https://github.com/A-Krivoshen/max-autopost
 * Description: Publish WordPress posts to MAX chats and channels. One message can include an image, text, and a button. Not an official MAX product.
 * Version: {version}
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Aleksey Krivoshein
 * Author URI: https://krivoshein.site
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: krivoshein-autopost-for-max
 */
"""
    source = replace_once(
        source,
        source[: source.index("if (!defined('ABSPATH')) exit;")],
        header + "\n",
        "plugin header",
    )
    source = replace_once(
        source,
        "require_once __DIR__ . '/includes/class-krv-max-github-updater.php';\n\n",
        "",
        "github updater require",
    )
    source = replace_once(
        source,
        "    private const UPDATE_REPO_URL = 'https://github.com/A-Krivoshen/max-autopost/';\n",
        "",
        "UPDATE_REPO_URL",
    )
    source = replace_once(
        source,
        "        self::init_update_checker();\n\n",
        "",
        "init_update_checker call",
    )
    source = replace_once(
        source,
        """    private static function init_update_checker(): void {
        if (!class_exists('KRV_MAX_GitHub_Updater')) return;
        KRV_MAX_GitHub_Updater::init(self::UPDATE_REPO_URL, __FILE__, 'max-autopost');
    }

""",
        "",
        "init_update_checker method",
    )
    source = replace_once(
        source,
        "add_menu_page('MAX Autopost','MAX Autopost',",
        "add_menu_page('Krivoshein Autopost for MAX','Krivoshein Autopost for MAX',",
        "admin menu title",
    )
    source = replace_once(
        source,
        "echo '<div class=\"wrap\"><h1>MAX Autopost (Free) ' . esc_html(self::VERSION) . '</h1>';",
        "echo '<div class=\"wrap\"><h1>Krivoshein Autopost for MAX ' . esc_html(self::VERSION) . '</h1>';",
        "settings title",
    )
    source = replace_once(
        source,
        """    private static function render_support_block(): void {
        echo '<hr style="margin:22px 0 16px;">';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:14px;margin-bottom:12px;">';
        echo '<p style="margin:0;font-size:14px;"><strong>Поддержка плагина:</strong> по всем вопросам пишите <a href="mailto:aleksey@krivoshein.site">aleksey@krivoshein.site</a>.</p>';
        echo '</div>';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #c5d9ed;padding:14px;margin-bottom:12px;border-left:4px solid #2271b1;">';
        echo '<p style="margin:0 0 8px;font-size:14px;"><span class="dashicons dashicons-star-filled" style="color:#dba617;vertical-align:text-bottom;"></span> <strong>Нравится плагин?</strong></p>';
        echo '<p style="margin:0 0 10px;font-size:13px;color:#3c434a;">Если MAX Autopost помогает вашему проекту, вы можете отблагодарить, оставив отзыв. Хороший отзыв помогает продвигать продукты и услуги.</p>';
        echo '<p style="margin:0 0 10px;font-size:13px;">';
        echo '<a class="button" style="background:#fff;border-color:#2271b1;color:#2271b1;" href="'.esc_url('https://yandex.ru/maps/org/ip_krivoshein_aleksey_sergeyevich/100156734340/reviews/').'" target="_blank" rel="noopener noreferrer">Оставить отзыв на Яндекс.Картах</a>';
        echo '</p>';
        echo '<p style="margin:0;font-size:12px;color:#646970;">Также вы можете ознакомиться с <a href="'.esc_url('https://krivoshein.site/prays-list/').'" target="_blank" rel="noopener noreferrer">другими услугами</a>.</p>';
        echo '</div>';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:14px;">';
        echo '<p style="margin-top:0;"><strong>Реклама</strong> · партнёрский блок FirstVDS.</p>';
        echo '<p style="margin:0 0 12px;">VPS/VDS-хостинг для сайтов, проектов и серверных задач.</p>';
        echo '<p style="margin:0;"><a class="button button-secondary" target="_blank" rel="noopener noreferrer" href="'.esc_url('https://firstvds.ru/?from=1168822').'">Перейти на FirstVDS</a></p>';
        echo '</div>';
    }
""",
        """    private static function render_support_block(): void {
        echo '<hr style="margin:22px 0 16px;">';
        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:14px;">';
        echo '<p style="margin:0;font-size:14px;"><strong>Поддержка плагина:</strong> по всем вопросам пишите <a href="mailto:aleksey@krivoshein.site">aleksey@krivoshein.site</a>.</p>';
        echo '</div>';
    }
""",
        "support block",
    )
    source = replace_once(
        source,
        """        echo '<p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="'.esc_url(self::GITHUB_REPO_URL).'">Оставить звезду на GitHub</a></p>';
        echo '<p class="description" style="margin-top:0;">Откроется страница репозитория — нажмите кнопку <strong>Star</strong> справа сверху.</p>';
""",
        """        echo '<p><a class="button" target="_blank" rel="noopener noreferrer" href="'.esc_url(self::GITHUB_REPO_URL).'">Исходный код на GitHub</a></p>';
""",
        "github link",
    )
    return source


def write_zip(folder: Path, zip_path: Path) -> None:
    if zip_path.exists():
        zip_path.unlink()
    with zipfile.ZipFile(zip_path, "w", compression=zipfile.ZIP_DEFLATED) as archive:
        for path in sorted(folder.rglob("*")):
            if path.is_file():
                archive.write(path, Path(SLUG) / path.relative_to(folder))


def main() -> None:
    if not README.is_file() or not LICENSE.is_file():
        fail("wporg/readme.txt or wporg/license.txt is missing")

    plugin_path = ROOT / "max-autopost.php"
    source = plugin_path.read_text(encoding="utf-8")
    version = plugin_version(source)
    stable = readme_stable_tag()
    if stable != version:
        fail(f"Stable tag {stable} does not match plugin version {version}")

    if DEST_ROOT.exists():
        shutil.rmtree(DEST_ROOT)
    DEST.mkdir(parents=True)

    patched = patch_plugin(source, version)
    (DEST / "max-autopost.php").write_text(patched, encoding="utf-8")
    shutil.copy2(ROOT / "uninstall.php", DEST / "uninstall.php")
    includes = DEST / "includes"
    includes.mkdir()
    shutil.copy2(ROOT / "includes" / "class-krv-max-cli.php", includes / "class-krv-max-cli.php")
    certs = DEST / "assets" / "certs"
    certs.mkdir(parents=True)
    shutil.copy2(ROOT / "assets" / "certs" / "russian-trusted-ca.pem", certs / "russian-trusted-ca.pem")
    shutil.copy2(README, DEST / "readme.txt")
    shutil.copy2(LICENSE, DEST / "license.txt")

    blob = "\n".join(path.read_text(encoding="utf-8", errors="replace") for path in DEST.rglob("*") if path.is_file() and path.suffix != ".pem")
    for needle in FORBIDDEN:
        if needle in blob:
            fail(f"package still contains {needle}")

    syntax = subprocess.run(
        ["php", "-l", str(DEST / "max-autopost.php"), str(DEST / "uninstall.php"), str(includes / "class-krv-max-cli.php")],
        capture_output=True,
        text=True,
    )
    if syntax.returncode != 0:
        fail(syntax.stdout + syntax.stderr)

    zip_path = DEST_ROOT / f"{SLUG}.zip"
    write_zip(DEST, zip_path)
    print(f"{DEST}")
    print(f"{zip_path}")


if __name__ == "__main__":
    main()
