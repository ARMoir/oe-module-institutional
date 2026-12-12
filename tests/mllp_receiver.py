"""Disposable synthetic MLLP receiver for installed OpenEMR acceptance."""
import socketserver
import threading

seen = set()
seen_lock = threading.Lock()


class Handler(socketserver.BaseRequestHandler):
    def handle(self):
        self.request.settimeout(5)
        data = b""
        while not data.endswith(b"\x1c\r"):
            chunk = self.request.recv(4096)
            if not chunk:
                return
            data += chunk
            if len(data) > 1024 * 1024:
                return
        if not data.startswith(b"\x0bMSH|"):
            return
        msh = data[1:].split(b"\r", 1)[0].split(b"|")
        if len(msh) < 12 or msh[10] != b"T":
            return
        if msh[2] == b"CI-DROP":
            with seen_lock:
                if msh[9] not in seen:
                    seen.add(msh[9])
                    return
        control_id = b'CI-WRONG-ID' if msh[2] == b'CI-MISMATCH' else msh[9]
        code = b"CA" if msh[2] == b"CI-COMMIT" else b"AA"
        ack = (b"MSH|^~\\&|CI|TEST|OE|TEST|||" + b"ACK|CI-ACK|T|2.5.1\r"
               + b"MSA|" + code + b"|" + control_id + b"\r")
        self.request.sendall(b"\x0b" + ack + b"\x1c\r")


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


if __name__ == "__main__":
    with Server(("0.0.0.0", 2575), Handler) as server:
        server.serve_forever()
