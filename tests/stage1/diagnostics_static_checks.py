#!/usr/bin/env python3
"""Static contracts for the GitHub issue help/diagnostics workflow."""
from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "source/usr/local/emhttp/plugins/zfs.snapsync"
SETTINGS_PAGE = PLUGIN / "php/settings.php"
DIAGNOSTICS_PAGE = PLUGIN / "php/diagnostics.php"


def assert_contains(text: str, needle: str, message: str) -> None:
    if needle not in text:
        raise AssertionError(message)


def extract_report_issue_block(settings: str) -> str:
    marker = '<h2>Report an issue</h2>'
    start = settings.find(marker)
    if start == -1:
        raise AssertionError("Help must include Report an issue")
    return settings[start:settings.index('</section>', start)]


def main() -> int:
    settings = (PLUGIN / "php/views/help.php").read_text() + (PLUGIN / "php/views/tools.php").read_text() + (PLUGIN / "php/workspace.php").read_text()
    if not DIAGNOSTICS_PAGE.is_file():
        raise AssertionError("diagnostics.php endpoint must exist")
    diagnostics = DIAGNOSTICS_PAGE.read_text()

    assert_contains(
        settings,
        "https://github.com/adnanklink/zfssnapsync-unraid/issues",
        "Help tab must link to the repository's GitHub issues page",
    )
    assert_contains(
        settings,
        "zfs_snapsync_diagnostics.zip",
        "Help tab must provide a diagnostics zip download button",
    )
    assert_contains(
        settings,
        "/plugins/zfs.snapsync/php/diagnostics.php",
        "Help tab diagnostics button must call the diagnostics endpoint",
    )

    assert_contains(settings, "Review before sharing", "the download must advise review")
    assert_contains(diagnostics, "summary.json", "diagnostics need one structured summary")
    for forbidden in ["zfsas_diagnostics_copy_text_file", "addFile(", "zfsas_diagnostics_redact"]:
        if forbidden in diagnostics:
            raise AssertionError("diagnostics must never copy or redact arbitrary input")
    report_issue_block = extract_report_issue_block(settings)
    for issue_field in [
        "description of the problem",
        "which system",
        "how to reproduce",
        "plugin version",
        "Unraid version",
        "diagnostics zip",
    ]:
        assert_contains(
            report_issue_block,
            issue_field,
            f"Report an issue help block must request {issue_field}",
        )

    print("PASS: diagnostics help/export static contracts")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
