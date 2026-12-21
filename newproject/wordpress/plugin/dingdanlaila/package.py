"""打包 A 站插件和独立中心服务。"""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED

root = Path(__file__).resolve().parent
dist = root / "dist"
dist.mkdir(exist_ok=True)
with ZipFile(dist / "dingdanlaila-1.4.2.zip", "w", ZIP_DEFLATED) as archive:
    for path in sorted((root / "site-plugin").iterdir()):
        if path.suffix in {".php", ".js", ".css"} or path.name in {"shipping-template.xlsx", "brand.jpg"}:
            archive.write(path, "dingdanlaila/" + path.name)

with ZipFile(dist / "dingdanlaila-hub-1.4.2.zip", "w", ZIP_DEFLATED) as archive:
    for file in [*sorted((root / "hub").glob("*.py")), root / "hub/portal.css", root / "hub/brand.jpg", root / "config.example.json",
                 root / "requirements.txt", root / "README.md", root / "site-plugin/shipping-template.xlsx"]:
        archive.write(file, file.relative_to(root))
