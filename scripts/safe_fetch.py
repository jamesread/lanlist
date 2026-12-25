"""
Outbound HTTP for URLs that users typed in (organizer websites, LPPS feeds, favicons).

Without a guard, an organizer could set their website to http://127.0.0.1:1337/ (OliveTin),
http://169.254.169.254/ (cloud metadata) or a LAN address, and the crawler would fetch it from
inside the server and log or store the answer: server-side request forgery (SSRF).

Importing this module replaces urllib3's create_connection (which requests uses for every
connection) with one that resolves the host itself, drops every address that is not public
internet, and connects only to an address it checked. Because the check happens on the socket
that is actually opened, it also covers redirects and DNS answers that change between lookups.

Use get(): it also ignores proxy settings from the environment (a proxy would be the address
connected to, so the check would see the proxy, not the target) and allows only http and https.
"""

from __future__ import annotations

import ipaddress
import socket
from urllib.parse import urlparse

import requests
import urllib3.exceptions
import urllib3.util.connection as _urllib3_connection

MAX_REDIRECTS = 5


class BlockedAddressError(OSError):
    """The host resolves only to private, loopback, link-local or otherwise non-public addresses."""


def is_public_address(address: str) -> bool:
    """True for a globally routable unicast address (not private, loopback, link-local, CGNAT...)."""
    try:
        ip = ipaddress.ip_address(address.split("%", 1)[0])
    except ValueError:
        return False
    if isinstance(ip, ipaddress.IPv6Address):
        if ip.ipv4_mapped is not None:
            ip = ip.ipv4_mapped
        elif ip.sixtofour is not None:
            ip = ip.sixtofour
        elif ip.teredo is not None:
            return False
    return ip.is_global and not ip.is_multicast


def _guarded_create_connection(
    address,
    timeout=socket._GLOBAL_DEFAULT_TIMEOUT,
    source_address=None,
    socket_options=None,
):
    """urllib3's create_connection, connecting only to public addresses."""
    host, port = address
    if host.startswith("["):
        host = host.strip("[]")

    try:
        host.encode("idna")
    except UnicodeError:
        raise urllib3.exceptions.LocationParseError(f"'{host}', label empty or too long") from None

    family = _urllib3_connection.allowed_gai_family()
    last_error: OSError | None = None
    blocked: list[str] = []

    for af, socktype, proto, _canonname, sockaddr in socket.getaddrinfo(host, port, family, socket.SOCK_STREAM):
        if not is_public_address(sockaddr[0]):
            blocked.append(sockaddr[0])
            continue

        sock = None
        try:
            sock = socket.socket(af, socktype, proto)
            if socket_options:
                for opt in socket_options:
                    sock.setsockopt(*opt)
            if timeout is not socket._GLOBAL_DEFAULT_TIMEOUT:
                sock.settimeout(timeout)
            if source_address:
                sock.bind(source_address)
            sock.connect(sockaddr)
            return sock
        except OSError as ex:
            last_error = ex
            if sock is not None:
                sock.close()

    if last_error is not None:
        raise last_error
    if blocked:
        raise BlockedAddressError(f"refusing to connect to {host}: not a public address ({', '.join(sorted(set(blocked)))})")
    raise OSError(f"getaddrinfo returned no addresses for {host}")


_urllib3_connection.create_connection = _guarded_create_connection

_session = requests.Session()
_session.trust_env = False
_session.max_redirects = MAX_REDIRECTS


def get(url: str, **kwargs) -> requests.Response:
    """requests.get for a user-supplied URL: http(s) only, public addresses only, no env proxies."""
    scheme = urlparse(url).scheme.lower()
    if scheme not in ("http", "https"):
        raise requests.exceptions.InvalidURL(f"unsupported URL scheme: {scheme or '(none)'}")
    return _session.get(url, **kwargs)
