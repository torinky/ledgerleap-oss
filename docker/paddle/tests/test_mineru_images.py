import base64
import importlib.util
import os
import sys
import tempfile
import types
import unittest
from contextlib import contextmanager
from pathlib import Path


ROOT_DIR = Path(__file__).resolve().parents[3]
MODULE_PATH = ROOT_DIR / "docker" / "mineru" / "app.py"


@contextmanager
def fastapi_stubs():
    original_fastapi = sys.modules.get("fastapi")
    fastapi = types.ModuleType("fastapi")
    class FastAPI:
        def __init__(self, *args, **kwargs): pass
        def get(self, *args, **kwargs): return lambda fn: fn
        def post(self, *args, **kwargs): return lambda fn: fn
    class HTTPException(Exception): pass
    class UploadFile: pass
    fastapi.FastAPI = FastAPI
    fastapi.File = lambda *a, **kw: None
    fastapi.UploadFile = UploadFile
    fastapi.HTTPException = HTTPException
    sys.modules["fastapi"] = fastapi
    try:
        yield
    finally:
        if original_fastapi is not None:
            sys.modules["fastapi"] = original_fastapi
        else:
            sys.modules.pop("fastapi", None)


def load_module():
    with fastapi_stubs():
        spec = importlib.util.spec_from_file_location("mineru_app_test_target", MODULE_PATH)
        module = importlib.util.module_from_spec(spec)
        assert spec.loader is not None
        spec.loader.exec_module(module)
        return module


class CollectVlmImagesTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.module = load_module()

    def test_collects_images_with_name_mime_data(self):
        with tempfile.TemporaryDirectory() as tmp:
            img_bytes = b"fake-jpeg-bytes"
            with open(os.path.join(tmp, "63f3.jpg"), "wb") as f:
                f.write(img_bytes)

            images, truncated = self.module.collect_vlm_images(tmp)

            self.assertEqual(len(images), 1)
            self.assertEqual(images[0]["name"], "63f3.jpg")
            self.assertEqual(images[0]["mime"], "image/jpeg")
            self.assertEqual(images[0]["data"], base64.b64encode(img_bytes).decode("ascii"))
            self.assertFalse(truncated)

    def test_returns_empty_when_no_images_dir(self):
        with tempfile.TemporaryDirectory() as tmp:
            images, truncated = self.module.collect_vlm_images(os.path.join(tmp, "images"))
            self.assertEqual(images, [])
            self.assertFalse(truncated)

    def test_skips_invalid_names(self):
        with tempfile.TemporaryDirectory() as tmp:
            with open(os.path.join(tmp, "a b.jpg"), "wb") as f:
                f.write(b"x")
            os.makedirs(os.path.join(tmp, "sub"), exist_ok=True)
            with open(os.path.join(tmp, "sub", "nested.jpg"), "wb") as f:
                f.write(b"x")

            images, _ = self.module.collect_vlm_images(tmp)

            self.assertEqual(images, [])

    def test_flags_truncated_when_total_exceeds_limit(self):
        with tempfile.TemporaryDirectory() as tmp:
            module = self.module
            original_total = module.MAX_TOTAL_IMAGE_BYTES
            original_per = module.MAX_BYTES_PER_IMAGE
            try:
                module.MAX_TOTAL_IMAGE_BYTES = 100
                module.MAX_BYTES_PER_IMAGE = 1000
                for i in range(2):
                    with open(os.path.join(tmp, f"img{i}.jpg"), "wb") as f:
                        f.write(b"a" * 80)

                images, truncated = module.collect_vlm_images(tmp)

                self.assertEqual(len(images), 1)
                self.assertTrue(truncated)
            finally:
                module.MAX_TOTAL_IMAGE_BYTES = original_total
                module.MAX_BYTES_PER_IMAGE = original_per

    def test_flags_truncated_when_single_file_exceeds_per_file_limit(self):
        with tempfile.TemporaryDirectory() as tmp:
            module = self.module
            original_per = module.MAX_BYTES_PER_IMAGE
            try:
                module.MAX_BYTES_PER_IMAGE = 10
                with open(os.path.join(tmp, "big.jpg"), "wb") as f:
                    f.write(b"a" * 80)
                with open(os.path.join(tmp, "small.jpg"), "wb") as f:
                    f.write(b"a" * 5)

                images, truncated = module.collect_vlm_images(tmp)

                self.assertEqual(len(images), 1)
                self.assertEqual(images[0]["name"], "small.jpg")
                self.assertTrue(truncated)
            finally:
                module.MAX_BYTES_PER_IMAGE = original_per


if __name__ == "__main__":
    unittest.main()