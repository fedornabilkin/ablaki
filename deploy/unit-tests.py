"""Run application unit suites with an independent, driver-free PHP CLI."""
import os
from pathlib import Path
import shutil
import subprocess
import sys

app = Path(__file__).resolve().parents[1] / "yii2"
php = shutil.which(os.environ.get("PHP_BINARY", "php"))
if not php:
    sys.exit("Install PHP CLI or set PHP_BINARY to its executable.")

# -n ignores both the developer's php.ini and its extension scan directory.
# Load mbstring only when it is a shared extension (Linux and Windows).
command = [php, "-n"]
if os.name == "nt":
    command += ["-d", "extension_dir=" + str(Path(php).resolve().parent / "ext")]
if subprocess.run(command + ["-r", "exit((int)!extension_loaded('mbstring'));"]).returncode:
    command += ["-d", "extension=mbstring"]
disabled = [
    "fsockopen", "pfsockopen", "stream_socket_client", "stream_socket_server",
    "stream_socket_pair", "socket_create", "gethostbyname", "gethostbynamel",
    "gethostbyaddr", "dns_get_record", "dns_get_mx", "checkdnsrr", "mail",
    "exec", "system", "shell_exec", "passthru", "popen", "proc_open", "pcntl_exec",
    "dl", "fopen", "file", "file_get_contents", "file_put_contents", "readfile",
    "copy", "rename", "unlink", "mkdir", "rmdir", "touch", "stream_context_set_default",
]
command += [
    "-d", "enable_dl=0", "-d", "allow_url_fopen=0", "-d", "allow_url_include=0",
    "-d", "disable_functions=" + ",".join(disabled),
    "-d", "auto_prepend_file=" + str(app / "tests/unit/isolation.php"),
]
suites = [app / "tests/release" / (name + ".php") for name in
          ("craft-domain", "world-event-domain", "world-build-input")]
suites += sorted((app / "tests/unit").glob("*-test.php"))
for suite in suites:
    result = subprocess.run(command + [str(suite)], cwd=app)
    if result.returncode:
        sys.exit(result.returncode)
print(f"Passed {len(suites)} isolated unit suites.")
