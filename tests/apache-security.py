"""Exercise the Dockerfile's Apache restrictions against a bind-mounted webroot.

Run with: python3 tests/apache-security.py
Requires Podman and the locally available php:8.3.38-apache image.
"""

import pathlib
import subprocess
import tempfile


def run(*args, **kwargs):
    return subprocess.run(args, check=True, text=True, capture_output=True, **kwargs)


dockerfile = pathlib.Path(__file__).resolve().parents[1] / "Dockerfile"
configuration = dockerfile.read_text().split("RUN printf", 1)[1]
configuration = "printf" + configuration.replace("\\\n", "")

with tempfile.TemporaryDirectory(prefix="apache-security-", dir="/tmp/opencode") as directory:
    root = pathlib.Path(directory)
    root.chmod(0o755)
    cases = {
        "/.git/config": 403,
        "/.git/objects/example": 403,
        "/nested/.git/HEAD": 403,
        "/.svn/entries": 403,
        "/nested/.private/secret.txt": 403,
        "/.env": 403,
        "/nested/.env": 403,
        "/composer.json": 403,
        "/backup.sql": 403,
        "/index.html": 200,
        "/nested/public.txt": 200,
    }
    for path in cases:
        target = root / path.lstrip("/")
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text("fixture\n")
    container = run(
        "podman", "run", "--detach", "--pull=never", "--network=none",
        "--volume", f"{root}:/var/www/html:ro,Z",
        "docker.io/library/php:8.3.38-apache", "sleep", "infinity",
    ).stdout.strip()
    try:
        run("podman", "exec", "-i", container, "sh", "-eu",
            input=configuration + "\napache2ctl -t\napache2ctl start\n")
        # A foreground local request waits for the server, without publishing a port.
        probe = r"""
        $path = $argv[1];
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen("127.0.0.1", 80);
            if ($socket) { break; }
            usleep(100000);
        }
        if (!$socket) { exit(1); }
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: localhost\r\n\r\n");
        echo fgets($socket);
        fclose($socket);
        """
        failures = []
        for path, expected in cases.items():
            status = run("podman", "exec", container, "php", "-r", probe, path).stdout.strip()
            actual = int(status.split()[1])
            print(f"{path}: {actual} (expected {expected})")
            if actual != expected:
                failures.append(path)
        if failures:
            raise SystemExit("Unexpected access: " + ", ".join(failures))
    finally:
        run("podman", "rm", "--force", container)
