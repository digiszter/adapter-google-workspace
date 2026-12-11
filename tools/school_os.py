#!/usr/bin/env python3
"""The School OS release of the developer host: the released School OS development image, pinned by digest in
dev/host.lock (bin/dev starts it; the host integration trial runs on it), found in its public registry.

  tools/school_os.py releases [IMAGE]           the image's releases, oldest first: VERSION CHANNEL
  tools/school_os.py latest [--fast] [IMAGE]    the newest release and its digest: VERSION IMAGE@DIGEST
  tools/school_os.py pin [--fast] [--newer] [IMAGE[:VERSION]]
                                                pin a release in dev/host.lock: the newest (stable by default, with
                                                --fast the newest fast or stable one) or the VERSION given; with
                                                --newer only a release after the pinned one (else nothing changes)
  tools/school_os.py check                      the pinned image is a School OS development image in its registry

IMAGE is <registry>/<owner>/<name> (default: the one dev/host.lock names). The registry is read anonymously, as the
image is public: no login, token or secret. A School OS release is a full SemVer tag: X.Y.Z is stable, X.Y.Z-fast.N
fast; a pinned image must be the development target of that release (its labels). The registry's other tags (a
signature's, an attestation's) are not releases.
Exit code 0: done; 1: a failure, e.g. the registry cannot be read (printed); 2: usage; 3: no such release (yet)."""

import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)
LOCK = os.path.join(REPO, "dev", "host.lock")
IMAGE = re.compile(r"^([a-z0-9.:-]+)/([a-z0-9._-]+(?:/[a-z0-9._-]+)+)$")
PINNED = re.compile(r"^([a-z0-9.:-]+(?:/[a-z0-9._-]+)+)@(sha256:[0-9a-f]{64})$")
RELEASE = re.compile(r"^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-fast\.([1-9][0-9]*))?$")
INDEX_TYPES = ("application/vnd.oci.image.index.v1+json", "application/vnd.docker.distribution.manifest.list.v2+json")
MANIFEST_TYPES = ("application/vnd.oci.image.manifest.v1+json", "application/vnd.docker.distribution.manifest.v2+json")
TIMEOUT = 30


class Failure(Exception):
    pass


class NoRelease(Failure):
    pass


def order(version):
    """A release's SemVer precedence: X.Y.Z-fast.N comes before X.Y.Z."""
    major, minor, patch, fast = RELEASE.match(version).groups()
    return (int(major), int(minor), int(patch), 0 if fast else 1, int(fast or 0))


def channel(version):
    return "fast" if RELEASE.match(version).group(4) else "stable"


def pinned():
    """dev/host.lock's image line: (repository, digest)."""
    try:
        with open(LOCK, encoding="utf-8") as handle:
            lines = [line.strip() for line in handle if line.strip() and not line.lstrip().startswith("#")]
    except OSError:
        raise Failure("dev/host.lock is missing: tools/school_os.py pin IMAGE")
    match = PINNED.match(lines[0]) if len(lines) == 1 else None
    if not match:
        raise Failure("dev/host.lock: not one image by digest (<registry>/<owner>/<name>@sha256:<64 hex>)")
    return match.group(1), match.group(2)


class Registry:
    """One image's repository in an OCI registry, read anonymously (a pull token of the registry's own token service,
    when it asks for one)."""

    def __init__(self, image):
        match = IMAGE.match(image)
        if not match:
            raise Failure("not an image (<registry>/<owner>/<name>): %s" % image)
        self.image, self.host, self.name = image, match.group(1), match.group(2)
        self.token = None

    def _open(self, path, accept=(), method="GET"):
        url = "https://%s/v2/%s/%s" % (self.host, self.name, path)
        for attempt in (1, 2):
            request = urllib.request.Request(url, method=method)
            if accept:
                request.add_header("Accept", ", ".join(accept))
            if self.token:
                request.add_header("Authorization", "Bearer " + self.token)
            try:
                return urllib.request.urlopen(request, timeout=TIMEOUT)
            except urllib.error.HTTPError as error:
                if error.code == 401 and attempt == 1 and not self.token:
                    self.token = self._anonymous_token(error.headers.get("WWW-Authenticate", ""))
                    continue
                raise Failure("%s: %s answered %d%s" % (self.image, path, error.code,
                                                        " (not public, or no such image)" if error.code in (401, 403, 404) else ""))
            except (urllib.error.URLError, OSError) as error:
                raise Failure("%s: the registry cannot be reached (%s)" % (self.image, error))

    def _anonymous_token(self, challenge):
        fields = dict(re.findall(r'(\w+)="([^"]*)"', challenge))
        if not challenge.lower().startswith("bearer ") or not fields.get("realm", "").startswith("https://"):
            raise Failure("%s: the registry asks for a login (%s)" % (self.image, challenge or "no challenge"))
        query = {"scope": "repository:%s:pull" % self.name}
        if fields.get("service"):
            query["service"] = fields["service"]
        try:
            with urllib.request.urlopen(fields["realm"] + "?" + urllib.parse.urlencode(query), timeout=TIMEOUT) as answer:
                doc = json.load(answer)
        except (urllib.error.URLError, OSError, ValueError) as error:
            raise Failure("%s: no anonymous pull token (%s): the image is not public" % (self.image, error))
        token = doc.get("token") or doc.get("access_token")
        if not token:
            raise Failure("%s: no anonymous pull token: the image is not public" % self.image)
        return token

    def _json(self, path, accept=()):
        with self._open(path, accept) as answer:
            return answer.headers, json.load(answer)

    def releases(self):
        tags, last = [], None
        while True:
            _, doc = self._json("tags/list?n=1000" + ("&last=" + urllib.parse.quote(last) if last else ""))
            page = doc.get("tags") or []
            tags += page
            if len(page) < 1000:
                break
            last = page[-1]
        return sorted((tag for tag in tags if RELEASE.match(tag)), key=order)

    def digest(self, reference):
        """The manifest digest of a tag (an index, when the image has several platforms): what `docker pull` pins."""
        with self._open("manifests/" + reference, INDEX_TYPES + MANIFEST_TYPES, method="HEAD") as answer:
            digest = answer.headers.get("Docker-Content-Digest", "")
        if not re.match(r"^sha256:[0-9a-f]{64}$", digest):
            raise Failure("%s:%s: the registry names no digest" % (self.image, reference))
        return digest

    def labels(self, digest):
        """The labels of the image of DIGEST (of its linux/amd64 image, when it is an index)."""
        headers, doc = self._json("manifests/" + digest, INDEX_TYPES + MANIFEST_TYPES)
        if doc.get("manifests"):
            amd64 = [m for m in doc["manifests"] if (m.get("platform") or {}).get("os") == "linux"
                     and (m.get("platform") or {}).get("architecture") == "amd64"]
            if not amd64:
                raise Failure("%s@%s: no linux/amd64 image" % (self.image, digest))
            headers, doc = self._json("manifests/" + amd64[0]["digest"], MANIFEST_TYPES)
        _, config = self._json("blobs/" + doc["config"]["digest"])
        return (config.get("config") or {}).get("Labels") or {}

    def development(self, digest, version=None):
        """DIGEST is the development image of School OS (of VERSION, when given): its labels say so."""
        labels = self.labels(digest)
        if labels.get("org.school-os.target") != "development":
            raise Failure("%s@%s: not a School OS development image (org.school-os.target: %s)"
                          % (self.image, digest, labels.get("org.school-os.target")))
        if version and labels.get("org.opencontainers.image.version") != version.split("-", 1)[0]:
            raise Failure("%s:%s: its image says version %s" % (self.image, version, labels.get("org.opencontainers.image.version")))
        return labels


def newest(registry, fast):
    found = [v for v in registry.releases() if fast or channel(v) == "stable"]
    if not found:
        raise NoRelease("%s: no %srelease yet%s" % (registry.image, "" if fast else "stable ",
                                                  "" if fast else " (a fast one: --fast)"))
    return found[-1]


def pinned_version(registry):
    """The release of the pinned image in REGISTRY's repository (the newest tag of its digest), or None."""
    image, digest = pinned()
    if image != registry.image:
        return None
    for version in reversed(registry.releases()):
        if registry.digest(version) == digest:
            return version
    return None


def write_lock(image, version, digest):
    os.makedirs(os.path.dirname(LOCK), exist_ok=True)
    with open(LOCK, "w", encoding="utf-8") as handle:
        handle.write("# The pinned School OS development image: School OS %s (%s), written by tools/school_os.py pin.\n"
                     "%s@%s\n" % (version, channel(version), image, digest))


def main(args):
    fast, newer = "--fast" in args, "--newer" in args
    args = [a for a in args if a not in ("--fast", "--newer")]
    if not args or args[0] not in ("releases", "latest", "pin", "check") or len(args) > 2 \
            or (args[0] == "check" and (len(args) > 1 or fast)) or (args[0] == "releases" and fast) \
            or (newer and args[0] != "pin"):
        print(__doc__.split("\n\n")[1], file=sys.stderr)
        return 2
    try:
        if args[0] == "check":
            image, digest = pinned()
            labels = Registry(image).development(digest)
            print("%s@%s: School OS %s, the development image (commit %s)" % (
                image, digest, labels.get("org.opencontainers.image.version"), labels.get("org.school-os.sos.commit")))
            return 0
        image, version = (args[1] if len(args) > 1 else pinned()[0]), None
        if args[0] == "pin" and RELEASE.match(image.rsplit(":", 1)[-1]) and "/" not in image.rsplit(":", 1)[-1]:
            image, version = image.rsplit(":", 1)
        registry = Registry(image)
        if args[0] == "releases":
            for found in registry.releases():
                print("%s %s" % (found, channel(found)))
            return 0
        if version and version not in registry.releases():
            raise NoRelease("%s: no release %s" % (image, version))
        version = version or newest(registry, fast)
        digest = registry.digest(version)
        if args[0] == "latest":
            print("%s %s@%s" % (version, image, digest))
            return 0
        if newer:
            current = pinned_version(registry)
            if current and order(version) <= order(current):
                print("dev/host.lock: School OS %s is pinned; %s is not newer: nothing changes" % (current, version))
                return 0
        registry.development(digest, version)
        write_lock(image, version, digest)
        print("dev/host.lock: School OS %s (%s), %s@%s" % (version, channel(version), image, digest))
        return 0
    except Failure as failure:
        print("tools/school_os.py: %s" % failure, file=sys.stderr)
        return 3 if isinstance(failure, NoRelease) else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
