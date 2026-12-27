"""
Unified VLM API Wrapper
Provides consistent API interface regardless of underlying VLM model (PaddleOCR, PaddleOCR-VL, etc.)
"""
from fastapi import FastAPI, File, UploadFile, HTTPException
from fastapi.responses import JSONResponse
import asyncio
import logging
import platform
import time
from pathlib import Path
import tempfile
import os
import glob
import shutil
import subprocess
import re
import base64
from typing import Optional, Dict, Any

logging.basicConfig(level=logging.INFO)
logger = logging.getLogger(__name__)

app = FastAPI(
    title="Unified VLM API",
    version="1.0.0",
    description="Unified interface for Vision-Language Models (PaddleOCR, PaddleOCR-VL, etc.)"
)

# Global variables for model backend
model_engine = None
model_type = None
initialization_error = None

def _normalize_mode(value: Optional[str], default: str = "auto") -> str:
    return (value if value is not None else default).strip().lower()

def _get_cache_roots() -> list[Path]:
    """Return candidate cache roots used by PaddleOCR / PaddleOCR-VL."""
    roots: list[Path] = []
    for env_name in ("VLM_CACHE_DIR", "PADDLEOCR_CACHE_DIR", "PADDLEX_HOME", "PADDLEOCR_HOME", "HF_HOME"):
        env_value = os.environ.get(env_name)
        if env_value:
            roots.append(Path(env_value).expanduser())

    home = Path.home()
    roots.extend([
        home / ".paddleocr" / "whl",
        home / ".paddlex" / "official_models",
        home / ".cache" / "huggingface" / "hub",
    ])

    unique_roots: list[Path] = []
    seen = set()
    for root in roots:
        resolved = root.expanduser()
        if resolved not in seen:
            seen.add(resolved)
            unique_roots.append(resolved)
    return unique_roots

def _backend_cache_marker_groups(vlm_model: str) -> list[list[Path]]:
    """Return acceptable marker sets that indicate a backend is already preloaded locally."""
    if vlm_model == "paddleocr-vl":
        return [[
            Path("PaddleOCR-VL/config.json"),
            Path("PaddleOCR-VL/model.safetensors"),
            Path("PP-DocLayoutV2/config.json"),
            Path("PP-DocLayoutV2/model.safetensors"),
            Path("PP-LCNet_x1_0_doc_ori/config.json"),
            Path("PP-LCNet_x1_0_doc_ori/model.safetensors"),
            Path("UVDoc/config.json"),
            Path("UVDoc/model.safetensors"),
        ]]

    if vlm_model == "paddleocr-vl-cpu":
        # GGUF model files for llama.cpp (PaddleOCR-VL-1.6-GGUF)
        return [[
            Path("PaddleOCR-VL-1.6.gguf"),
            Path("PaddleOCR-VL-1.6-mmproj.gguf"),
        ]]

    if vlm_model == "paddleocr-vl-mlx":
        # MLX-VLM uses HuggingFace cache (safetensors format)
        return [[
            Path("models--PaddlePaddle--PaddleOCR-VL"),
        ]]

    # PaddleOCR(lang='japan') currently downloads a Japanese PP-OCRv4 recognition model,
    # while older environments may still hold the previous multilingual PP-OCRv3 cache.
    # Accept either tarball-based or extracted-model layouts so warmed caches stay reusable.
    return [
        [
            Path("det/ml/Multilingual_PP-OCRv3_det_infer/Multilingual_PP-OCRv3_det_infer.tar"),
            Path("rec/japan/japan_PP-OCRv4_rec_infer/japan_PP-OCRv4_rec_infer.tar"),
            Path("cls/ch_ppocr_mobile_v2.0_cls_infer/ch_ppocr_mobile_v2.0_cls_infer.tar"),
        ],
        [
            Path("det/ml/Multilingual_PP-OCRv3_det_infer/inference.pdiparams"),
            Path("rec/japan/japan_PP-OCRv4_rec_infer/inference.pdiparams"),
            Path("cls/ch_ppocr_mobile_v2.0_cls_infer/inference.pdiparams"),
        ],
        [
            Path("det/ml/Multilingual_PP-OCRv3_det_infer/Multilingual_PP-OCRv3_det_infer.tar"),
            Path("rec/ml/Multilingual_PP-OCRv3_rec_infer/Multilingual_PP-OCRv3_rec_infer.tar"),
            Path("cls/ch_ppocr_mobile_v2.0_cls_infer/ch_ppocr_mobile_v2.0_cls_infer.tar"),
        ],
        [
            Path("det/ml/Multilingual_PP-OCRv3_det_infer/inference.pdiparams"),
            Path("rec/ml/Multilingual_PP-OCRv3_rec_infer/inference.pdiparams"),
            Path("cls/ch_ppocr_mobile_v2.0_cls_infer/inference.pdiparams"),
        ],
    ]

def _is_backend_cached(vlm_model: str) -> bool:
    """Detect whether the requested backend has been preloaded locally."""
    marker_groups = _backend_cache_marker_groups(vlm_model)
    for root in _get_cache_roots():
        for markers in marker_groups:
            if all((root / marker).exists() for marker in markers):
                logger.info(f"Cache detected for '{vlm_model}': {root}")
                return True

    logger.info(f"No complete local cache found for '{vlm_model}'")
    return False

def _resolve_offline_mode(vlm_model: str) -> bool:
    """Decide whether the backend should be forced into offline/source-check-disabled mode."""
    mode = _normalize_mode(os.environ.get("VLM_OFFLINE"), "auto")
    cached = _is_backend_cached(vlm_model)

    if mode in {"1", "true", "yes", "on", "offline"}:
        if not cached:
            raise RuntimeError(
                f"VLM_OFFLINE={mode} but no complete local cache was found for '{vlm_model}'."
            )
        logger.info("Offline mode: FORCED ON (VLM_OFFLINE=1) -> using local cache only")
        return True

    if mode in {"0", "false", "no", "off", "online"}:
        logger.info("Offline mode: FORCED OFF (VLM_OFFLINE=0) -> source check remains enabled")
        return False

    if cached:
        logger.info("Offline mode: AUTO -> cache found, disabling model source check")
        return True

    logger.info("Offline mode: AUTO -> no cache found, keeping online source check enabled")
    return False

def _configure_model_source_check(vlm_model: str) -> None:
    """Set PaddleOCR source-check behavior before model initialization."""
    disable_source_check = _resolve_offline_mode(vlm_model)
    os.environ["PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK"] = "True" if disable_source_check else "False"
    logger.info(
        "PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK=%s",
        os.environ["PADDLE_PDX_DISABLE_MODEL_SOURCE_CHECK"],
    )

def _get_paddleocr_version() -> str:
    """Return installed paddleocr version string (e.g. '2.7.3', '3.7.0')."""
    try:
        from paddleocr import __version__
        return __version__
    except ImportError:
        return "0.0.0"

def _is_paddleocr_v3() -> bool:
    """Check if installed paddleocr is v3.x or newer (uses PaddleX backend)."""
    ver = _get_paddleocr_version()
    major = ver.split('.')[0] if '.' in ver else '0'
    return major.isdigit() and int(major) >= 3

def initialize_paddleocr():
    """Initialize PaddleOCR (OCR-only) backend.

    Supports both old (2.x) and new (3.x) paddleocr APIs automatically.
    - 2.x: PaddleOCR(use_gpu=..., use_angle_cls=..., lang='japan', ...)
    - 3.x: PaddleOCR(use_textline_orientation=..., ocr_version='PP-OCRv6', ...)
    """
    _configure_model_source_check("paddleocr")
    from paddleocr import PaddleOCR
    ver = _get_paddleocr_version()
    logger.info(f"Initializing PaddleOCR backend (version: {ver})...")

    if _is_paddleocr_v3():
        kwargs = {
            "lang": 'japan',
            "use_textline_orientation": True,
            "return_word_box": True,
            "use_doc_unwarping": False,
            "text_det_limit_side_len": 960,
            "enable_mkldnn": False,
        }
        tier = os.environ.get("PADDLEOCR_MODEL_TIER", "medium").lower()
        if tier == "tiny":
            kwargs["text_detection_model_name"] = "PP-OCRv6_det_tiny"
            kwargs["text_recognition_model_name"] = "PP-OCRv6_rec_tiny"
        elif tier == "small":
            kwargs["text_detection_model_name"] = "PP-OCRv6_det_small"
            kwargs["text_recognition_model_name"] = "PP-OCRv6_rec_small"
        else:
            kwargs["ocr_version"] = "PP-OCRv6"

        engine = PaddleOCR(**kwargs)
        logger.info(f"PaddleOCR v{ver} PP-OCRv6 initialized (tier: {tier}, mkldnn: disabled)")
    else:
        device = os.environ.get("PADDLEOCR_DEVICE", "cpu")
        engine = PaddleOCR(
            use_angle_cls=True,
            lang='japan',
            use_gpu=device.lower() == "gpu",
            use_space_char=True,
            det_db_score_mode='slow',
            det_limit_side_len=960,
            return_word_box=True,
            use_doc_unwarping=True,
            show_log=False,
        )
        logger.info(f"PaddleOCR v{ver} initialized (device: {device})")
    return engine, "paddleocr"

def initialize_paddleocr_vl():
    """Initialize PaddleOCR-VL (GPU) via PaddlePaddle native pipeline"""
    _configure_model_source_check("paddleocr-vl")
    from paddleocr import PaddleOCRVL
    logger.info("Initializing PaddleOCR-VL backend (GPU)...")
    
    device = os.environ.get("PADDLEOCR_DEVICE", "gpu")
    
    engine = PaddleOCRVL(
        device=device,
        use_doc_orientation_classify=True,
        use_layout_detection=True,
        use_doc_unwarping=True,
        use_chart_recognition=True,
        format_block_content=True
    )
    logger.info(f"PaddleOCR-VL initialized successfully (device: {device})")
    return engine, "paddleocr-vl"

def initialize_paddleocr_vl_cpu():
    """Initialize PaddleOCR-VL-1.6 via PaddlePaddle CPU

    Requires paddlepaddle CPU binary (installed via Dockerfile from official CPU index).
    Community-confirmed CPU-capable: DEV Community benchmarks, Zenn/tech blogs,
    Ollama ecosystem (MedAIBase/PaddleOCR-VL).

    Key: PaddlePaddle 公式 CPU バイナリ + device="cpu" で動作。
    PyTorch/Transformers 経由では不可（FlashAttention/BFloat16 が GPU を自動検出しクラッシュ）。
    """
    from paddleocr import PaddleOCRVL

    logger.info('Initializing PaddleOCR-VL-1.6 on CPU...')

    engine = PaddleOCRVL(
        pipeline_version='v1.6',
        device='cpu',
        use_doc_orientation_classify=True,
        use_layout_detection=True,
        use_doc_unwarping=True,
        use_chart_recognition=True,
        format_block_content=True
    )
    logger.info('PaddleOCR-VL-1.6 (CPU) initialized successfully')
    return engine, 'paddleocr-vl-cpu'

def initialize_marker():
    """Initialize Marker (PDF to Markdown) backend"""
    import subprocess
    logger.info("Initializing Marker backend...")
    
    # Check if marker_single command is available
    try:
        subprocess.run(["marker_single", "--help"], check=True, capture_output=True, timeout=30)
        logger.info("Marker CLI initialized successfully")
        return None, "marker"  # Marker uses CLI, no Python object needed
    except (subprocess.CalledProcessError, FileNotFoundError, subprocess.TimeoutExpired) as e:
        raise RuntimeError(f"Marker CLI not available: {e}")

def _patch_mineru_config(gpu_available: bool) -> None:
    """Patch magic-pdf.json device-mode based on GPU availability.

    MinerU reads device-mode from its config file, not from env vars alone.
    This function patches the config at runtime so onnxruntime-gpu (when
    available) and PyTorch models use CUDA.
    """
    import json
    config_paths = [
        "/root/magic-pdf.json",
        os.path.expanduser("~/.magic-pdf.json"),
        os.path.join(os.path.dirname(__file__), "..", "mineru", "magic-pdf.json"),
    ]
    for path in config_paths:
        resolved = os.path.realpath(path) if os.path.exists(path) else path
        if os.path.exists(resolved):
            try:
                with open(resolved, "r") as f:
                    config = json.load(f)
                device_mode = "cuda" if gpu_available else "cpu"
                if config.get("device-mode") != device_mode:
                    config["device-mode"] = device_mode
                    with open(resolved, "w") as f:
                        json.dump(config, f, indent=2)
                    logger.info(f"MinerU config patched: {resolved} device-mode → {device_mode}")
                else:
                    logger.info(f"MinerU config already set: device-mode={device_mode}")
                return
            except Exception as e:
                logger.warning(f"Failed to patch MinerU config at {resolved}: {e}")
    logger.warning("No magic-pdf.json found to patch; MinerU may default to CPU")

def initialize_mineru():
    """Initialize MinerU (PDF to Markdown) backend"""
    import subprocess
    import torch
    logger.info("Initializing MinerU backend...")
    
    # Auto-detect GPU
    use_cuda = torch.cuda.is_available()
    if use_cuda:
        logger.info("GPU detected: enabling CUDA for MinerU")
        os.environ.pop('CUDA_VISIBLE_DEVICES', None)
        os.environ['DEVICE_MODE'] = 'cuda'
        os.environ['OMP_NUM_THREADS'] = '4'
    else:
        logger.info("No GPU detected: running MinerU in CPU mode")
        os.environ['CUDA_VISIBLE_DEVICES'] = ''
        os.environ['DEVICE_MODE'] = 'cpu'

    # Patch magic-pdf.json so onnxruntime models also use GPU
    _patch_mineru_config(use_cuda)
    
    # Check if mineru command is available
    try:
        subprocess.run(["mineru", "--help"], check=True, capture_output=True, timeout=10)
        logger.info("MinerU CLI initialized successfully")
        return None, "mineru"  # MinerU uses CLI, no Python object needed
    except (subprocess.CalledProcessError, FileNotFoundError, subprocess.TimeoutExpired) as e:
        raise RuntimeError(f"MinerU CLI not available: {e}")

def _is_apple_silicon() -> bool:
    """Detect whether running on Apple Silicon (Mac M-series)."""
    return platform.system() == "Darwin" and platform.processor() == "arm"

def _check_mlx_installed() -> Optional[str]:
    """Check if mlx-vlm is installed and return its version, or None."""
    try:
        import mlx_vlm
        return getattr(mlx_vlm, "__version__", "unknown")
    except ImportError:
        return None

def initialize_paddleocr_vl_mlx():
    """Initialize PaddleOCR-VL-1.6 via MLX-VLM (Apple Silicon, Metal-accelerated)

    Requires: pip install mlx-vlm (Mac host only, NOT Docker-compatible).
    MLX uses Apple Metal GPU directly — Docker/VM cannot access it.

    Model: PaddlePaddle/PaddleOCR-VL on HuggingFace.
    First run downloads ~2 GB model weights to ~/.cache/huggingface/hub/.

    Ref: https://github.com/Blaizzy/mlx-vlm (PaddleOCR-VL supported natively)
    Ref: PaddleOCR FAQ #16823 recommends MLX-VLM for macOS deployment.
    """
    from mlx_vlm import load
    from mlx_vlm.prompt_utils import apply_chat_template

    mlx_version = _check_mlx_installed()
    if mlx_version is None:
        raise RuntimeError(
            "mlx-vlm is not installed. Install with: pip install mlx-vlm\n"
            "Or run: ./scripts/start-vlm-mlx.sh --install"
        )

    logger.info(f"MLX-VLM version: {mlx_version}")
    logger.info("Initializing PaddleOCR-VL (MLX-VLM) backend for Apple Silicon...")

    model_path = os.environ.get("MLX_MODEL_PATH", "PaddlePaddle/PaddleOCR-VL")
    logger.info(f"Loading model: {model_path} (first run downloads ~2 GB)")

    model, processor = load(model_path)

    engine = {
        "model": model,
        "processor": processor,
    }
    logger.info("PaddleOCR-VL (MLX-VLM) initialized successfully (device: Metal/ANE)")
    return engine, "paddleocr-vl-mlx"

@app.on_event("startup")
async def startup_event():
    """Initialize the appropriate VLM backend based on hardware and env.

    Resolution order:
    1. Detect hardware (RAM, GPU, VRAM, Metal, platform)
    2. Resolve backend using VLM_MODEL env + hardware constraints
    3. If requested backend is impossible, refuse with reason or fall back
    """
    global model_engine, model_type, initialization_error

    from docker.paddle.hardware_detect import detect, resolve_backend

    vlm_model = os.environ.get("VLM_MODEL", "paddleocr").lower()
    hw = detect()
    decision = resolve_backend(requested_model=vlm_model, hw=hw)

    # Log any warnings
    for w in decision.warnings:
        logger.warning("⚠  %s", w)

    # Refuse if hardware insufficient and no viable fallback
    if decision.refuse:
        initialization_error = decision.refuse_reason
        logger.error("=" * 80)
        logger.error("❌ REFUSING to start: %s", decision.refuse_reason)
        if decision.fallback_from:
            logger.error(
                "   Requested '%s', but hardware does not meet requirements.",
                decision.fallback_from,
            )
        logger.error("   Set VLM_MODEL to a lighter backend (e.g. paddleocr) or "
                     "increase container memory.")
        logger.error("=" * 80)
        model_engine = None
        model_type = None
        return

    # If fallback occurred (e.g. marker→paddleocr), log it
    if decision.fallback_from and decision.backend != decision.fallback_from:
        logger.warning(
            "⚠  '%s' overridden → '%s' due to hardware constraints",
            decision.fallback_from, decision.backend,
        )

    logger.info("=" * 80)
    logger.info("Initializing VLM backend: %s", decision.backend)
    logger.info("=" * 80)

    try:
        if decision.backend == "paddleocr-vl":
            model_engine, model_type = initialize_paddleocr_vl()
        elif decision.backend == "paddleocr-vl-cpu":
            model_engine, model_type = initialize_paddleocr_vl_cpu()
        elif decision.backend == "paddleocr-vl-mlx":
            model_engine, model_type = initialize_paddleocr_vl_mlx()
        elif decision.backend == "marker":
            model_engine, model_type = initialize_marker()
        elif decision.backend == "mineru":
            model_engine, model_type = initialize_mineru()
        else:  # paddleocr
            model_engine, model_type = initialize_paddleocr()

        logger.info("=" * 80)
        logger.info("✅ SUCCESS! Model type: %s", model_type)
        logger.info("=" * 80)

    except Exception as e:
        error_msg = str(e)
        initialization_error = error_msg
        logger.error("=" * 80)
        logger.error("❌ FAILED to initialize VLM backend")
        logger.error("Error: %s", error_msg)
        logger.error("=" * 80)
        model_engine = None
        model_type = None

def _resolve_health_device() -> str:
    """Report the correct compute device for the active backend.

    - marker / mineru: torch CUDA check (these backends run torch models)
    - paddleocr-vl-mlx: Metal/ANE (Apple Silicon)
    - paddleocr / paddleocr-vl: PADDLEOCR_DEVICE env var
    """
    if model_type in ("marker", "mineru"):
        import torch
        return "cuda" if torch.cuda.is_available() else "cpu"
    if model_type == "paddleocr-vl-mlx":
        return "Metal/ANE"
    return os.environ.get("PADDLEOCR_DEVICE", "cpu")

@app.get("/health")
async def health_check():
    """Health check endpoint - consistent across all VLM backends"""
    # Check if initialization was successful (model_type is set)
    if model_type is None:
        raise HTTPException(
            status_code=503,
            detail={
                "status": "unhealthy",
                "model": "unknown",
                "error": initialization_error or "Model not initialized"
            }
        )
    
    device = _resolve_health_device()
    return {
        "status": "healthy",
        "model": model_type,
        "device": device
    }

def process_with_paddleocr(file_path: str) -> Dict[str, Any]:
    """Process document with PaddleOCR backend

    Supports both old (2.x) and new (3.x) output formats automatically:
    - 2.x: engine.ocr(img) returns [[bbox, (text, conf)], ...] or None
    - 3.x: engine.ocr(img) returns [{'rec_texts': [...], 'rec_scores': [...], ...}]
    """
    import cv2
    import numpy as np
    from PIL import Image
    
    if Path(file_path).suffix.lower() == '.pdf':
        import fitz
        doc = fitz.open(file_path)
        page = doc[0]
        pix = page.get_pixmap(matrix=fitz.Matrix(2, 2))
        img_data = pix.tobytes("png")
        import io
        pil_img = Image.open(io.BytesIO(img_data)).convert('RGB')
        img = cv2.cvtColor(np.array(pil_img), cv2.COLOR_RGB2BGR)
        doc.close()
    else:
        img = cv2.imread(file_path)
        if img is None:
            pil_img = Image.open(file_path).convert('RGB')
            img = cv2.cvtColor(np.array(pil_img), cv2.COLOR_RGB2BGR)

    result = model_engine.ocr(img)

    text_lines = []
    text_blocks = []
    key_value_pairs = []
    html_parts = ["<html><body>"]
    confidences = []

    if result:
        if _is_paddleocr_v3():
            # v3.x: list of OCRResult objects (PaddleX pipeline results, dict-like)
            for page in result:
                if not hasattr(page, 'get'):
                    continue
                rec_texts = page.get('rec_texts') or []
                rec_scores = page.get('rec_scores') or []
                rec_polys = page.get('rec_polys') or []
                dt_polys = page.get('dt_polys') or []

                # Use det polys for bboxes if rec_polys empty
                polys = rec_polys if rec_polys else dt_polys

                for idx in range(len(rec_texts)):
                    text = rec_texts[idx] or ''
                    confidence = float(rec_scores[idx]) if idx < len(rec_scores) else 1.0
                    poly = polys[idx] if idx < len(polys) else None

                    if not text.strip():
                        continue

                    confidences.append(confidence)
                    text_lines.append(text)
                    html_parts.append(f"<p>{text}</p>")

                    block = {"type": "text", "content": text, "confidence": confidence, "line_index": idx}
                    if poly is not None and len(poly) >= 4:
                        try:
                            block["bbox"] = [[float(p[0]), float(p[1])] for p in poly[:4]]
                        except (ValueError, TypeError):
                            pass
                    text_blocks.append(block)

                    if ':' in text or '：' in text:
                        parts = text.replace('：', ':').split(':', 1)
                        if len(parts) == 2:
                            key, value = parts[0].strip(), parts[1].strip()
                            if key and value:
                                kv = {"key": key, "value": value, "confidence": confidence}
                                if poly is not None and len(poly) >= 4:
                                    try:
                                        kv["bbox"] = [[float(p[0]), float(p[1])] for p in poly[:4]]
                                    except (ValueError, TypeError):
                                        pass
                                key_value_pairs.append(kv)
        else:
            # v2.x: [[bbox, (text, conf)], ...]
            if isinstance(result, list) and len(result) > 0:
                first_page = result[0]
                if isinstance(first_page, list):
                    for idx, line in enumerate(first_page):
                        if len(line) >= 2:
                            bbox = line[0]
                            text_info = line[1]
                            text = text_info[0]
                            confidence = float(text_info[1]) if len(text_info) > 1 else 1.0

                            if not text.strip():
                                continue

                            confidences.append(confidence)
                            text_lines.append(text)
                            html_parts.append(f"<p>{text}</p>")

                            block = {"type": "text", "content": text, "confidence": confidence, "line_index": idx}
                            if bbox and len(bbox) >= 4:
                                block["bbox"] = [[float(p[0]), float(p[1])] for p in bbox]
                            text_blocks.append(block)

                            if ':' in text or '：' in text:
                                parts = text.replace('：', ':').split(':', 1)
                                if len(parts) == 2:
                                    key, value = parts[0].strip(), parts[1].strip()
                                    if key and value:
                                        kv = {"key": key, "value": value, "confidence": confidence}
                                        if bbox and len(bbox) >= 4:
                                            kv["bbox"] = [[float(p[0]), float(p[1])] for p in bbox]
                                        key_value_pairs.append(kv)

    html_parts.append("</body></html>")
    avg_confidence = sum(confidences) / len(confidences) if confidences else 0.0

    return {
        "html": "\n".join(html_parts),
        "markdown": "\n\n".join(text_lines),
        "confidence": avg_confidence,
        "structured_data": {
            "pages": [{"page_index": 0, "text_lines": text_lines, "line_count": len(text_lines)}],
            "text_blocks": text_blocks,
            "tables": [],
            "key_value_pairs": key_value_pairs,
        },
    }

# 応答の肥大でジョブが落ちないよう、画像は上限付きでバンドルする。
MAX_BYTES_PER_VLM_IMAGE = 5 * 1024 * 1024
MAX_TOTAL_VLM_IMAGE_BYTES = 20 * 1024 * 1024


def collect_vlm_images(images_dir: str) -> tuple:
    """
    MinerU 出力の images/ ディレクトリを走査し、base64 画像のリストを返す。

    1 ファイル 5 MB・合計 20 MB を上限とし、超過分は詰めずに
    2 番目の戻り値 images_truncated に True を立てる。
    名前は [A-Za-z0-9._-]+ に一致するものだけを許す。
    """
    images = []
    images_truncated = False
    total_bytes = 0

    if not os.path.isdir(images_dir):
        return images, images_truncated

    for img_path in glob.glob(os.path.join(images_dir, "*")):
        if not os.path.isfile(img_path):
            continue
        name = os.path.basename(img_path)
        if not re.match(r'^[A-Za-z0-9._-]+$', name):
            continue

        try:
            size = os.path.getsize(img_path)
            if size > MAX_BYTES_PER_VLM_IMAGE:
                # 単一ファイルが上限を超える場合も、切り詰め扱いにして旗を立てる。
                images_truncated = True
                continue
            if total_bytes + size > MAX_TOTAL_VLM_IMAGE_BYTES:
                images_truncated = True
                break

            with open(img_path, "rb") as f:
                data = f.read()
        except Exception:
            continue

        images.append({
            "name": name,
            "mime": _guess_image_mime(name),
            "data": base64.b64encode(data).decode("ascii"),
        })
        total_bytes += size

    return images, images_truncated


def _guess_image_mime(name: str) -> str:
    ext = os.path.splitext(name)[1].lower()
    if ext in [".png"]:
        return "image/png"
    if ext in [".jpg", ".jpeg"]:
        return "image/jpeg"
    if ext in [".gif"]:
        return "image/gif"
    if ext in [".webp"]:
        return "image/webp"
    return "image/jpeg"


def _parse_html_table(html_table: str) -> str:
    """Normalize an HTML <table> string for rendering.

    MinerU outputs tables with colspan/rowspan for merged cells, which the
    browser renders correctly. This function performs cleanup:
    - Wraps the first non-empty row in <thead> for header styling
    - Removes rows where every cell is empty (whitespace-only)
    - Adds &nbsp; to empty <td> cells to prevent browser collapse
    - Normalizes attribute spacing
    """
    import re
    cleaned = html_table.strip()
    # Normalize consecutive whitespace between attributes (but not inside cell content)
    cleaned = re.sub(r'\s{2,}', ' ', cleaned)

    # Parse table into rows
    rows_re = re.finditer(r'<tr>(.*?)</tr>', cleaned, re.DOTALL | re.IGNORECASE)
    all_rows = []
    for match in rows_re:
        row_content = match.group(1)
        all_rows.append(row_content)

    if not all_rows:
        return cleaned

    # Detect empty rows (all td/th cells are empty or whitespace-only)
    cell_content_re = re.compile(r'<t[dh][^>]*>(.*?)</t[dh]>', re.DOTALL | re.IGNORECASE)

    def row_is_empty(row_content: str) -> bool:
        cells = cell_content_re.findall(row_content)
        if not cells:
            return False
        return all(
            re.match(r'^\s*$', cell) is not None
            for cell in cells
        )

    def clean_cells(row_content: str) -> str:
        def add_nbsp(match):
            inner = match.group(1).strip()
            if not inner:
                return re.sub(r'(</t[dh]>)', r'&nbsp;\1', match.group(0), count=1)
            return match.group(0)
        return cell_content_re.sub(add_nbsp, row_content)

    non_empty_rows = []
    header_count = 0

    for idx, row_content in enumerate(all_rows):
        if row_is_empty(row_content) and header_count > 0:
            continue
        if not row_is_empty(row_content) or idx == 0:
            non_empty_rows.append(row_content)
            if not row_is_empty(row_content):
                header_count += 1

    if not non_empty_rows:
        return cleaned

    # Rebuild table with proper tags
    result = '<table>'
    for idx, row_content in enumerate(non_empty_rows):
        cells_html = clean_cells(row_content)
        if idx == 0:
            result += f'<thead><tr>{cells_html}</tr></thead>'
        else:
            result += f'<tr>{cells_html}</tr>'
    result += '</table>'

    return result


def parse_markdown_structure(markdown_text: str) -> Dict[str, Any]:
    """
    Parse Markdown text into structured data compatible with PaddleOCR output format
    
    Extracts:
    - Text blocks with types (header, paragraph, list, table, etc.)
    - Tables (Markdown pipe-style AND HTML <table> format)
    - Key-Value pairs (lines with colons)
    """
    import re
    
    text_blocks = []
    tables = []
    key_value_pairs = []
    
    html_table_pattern = re.compile(r'<table>.*?</table>', re.DOTALL | re.IGNORECASE)
    html_tables = html_table_pattern.findall(markdown_text)
    
    for tidx, html_table in enumerate(html_tables):
        cleaned_html = _parse_html_table(html_table)
        tables.append({
            "type": "table",
            "html": cleaned_html,
            "markdown": html_table,
            "line_index": 0,
            "confidence": 0.90
        })
        text_blocks.append({
            "type": "table",
            "content": html_table,
            "line_index": 0,
            "confidence": 0.90
        })
    
    cleaned_markdown = html_table_pattern.sub('', markdown_text)
    
    lines = cleaned_markdown.split('\n')
    current_paragraph = []
    in_table = False
    table_lines = []
    line_index = 0
    
    for idx, line in enumerate(lines):
        stripped = line.strip()
        
        if not stripped:
            # Empty line: flush current paragraph
            if current_paragraph:
                text_blocks.append({
                    "type": "text",
                    "content": '\n'.join(current_paragraph),
                    "line_index": line_index,
                    "confidence": 0.95
                })
                current_paragraph = []
                line_index = idx + 1
            continue
        
        # Header detection
        if stripped.startswith('#'):
            if current_paragraph:
                text_blocks.append({
                    "type": "text",
                    "content": '\n'.join(current_paragraph),
                    "line_index": line_index,
                    "confidence": 0.95
                })
                current_paragraph = []
            
            level = len(re.match(r'^#+', stripped).group())
            header_text = stripped.lstrip('#').strip()
            text_blocks.append({
                "type": f"header_{level}",
                "content": header_text,
                "line_index": idx,
                "confidence": 0.98
            })
            line_index = idx + 1
            continue
        
        # Table detection (Markdown table format)
        if '|' in stripped and not stripped.startswith('!['):
            if not in_table:
                # Start of table
                if current_paragraph:
                    text_blocks.append({
                        "type": "text",
                        "content": '\n'.join(current_paragraph),
                        "line_index": line_index,
                        "confidence": 0.95
                    })
                    current_paragraph = []
                in_table = True
                table_lines = []
                line_index = idx
            
            table_lines.append(stripped)
            continue
        elif in_table:
            # End of table
            if table_lines:
                # Parse table structure
                table_html = parse_markdown_table(table_lines)
                tables.append({
                    "type": "table",
                    "html": table_html,
                    "markdown": '\n'.join(table_lines),
                    "line_index": line_index,
                    "confidence": 0.90
                })
                text_blocks.append({
                    "type": "table",
                    "content": '\n'.join(table_lines),
                    "line_index": line_index,
                    "confidence": 0.90
                })
            in_table = False
            table_lines = []
            line_index = idx
        
        # List detection
        if re.match(r'^[-*+]\s', stripped) or re.match(r'^\d+\.\s', stripped):
            if current_paragraph:
                text_blocks.append({
                    "type": "text",
                    "content": '\n'.join(current_paragraph),
                    "line_index": line_index,
                    "confidence": 0.95
                })
                current_paragraph = []
            
            text_blocks.append({
                "type": "list_item",
                "content": re.sub(r'^[-*+\d.]\s+', '', stripped),
                "line_index": idx,
                "confidence": 0.95
            })
            line_index = idx + 1
            continue
        
        # Key-Value detection (similar to PaddleOCR logic)
        if ':' in stripped or '：' in stripped:
            normalized = stripped.replace('：', ':')
            if normalized.count(':') == 1:
                parts = normalized.split(':', 1)
                if len(parts) == 2:
                    key = parts[0].strip()
                    value = parts[1].strip()
                    # Filter out time-like patterns and ensure meaningful content
                    if (key and value and 
                        len(key) > 1 and len(key) < 50 and 
                        not re.match(r'^\d{1,2}$', key)):  # Not just numbers (time)
                        key_value_pairs.append({
                            "key": key,
                            "value": value,
                            "confidence": 0.92,
                            "line_index": idx
                        })
        
        # Regular paragraph text
        current_paragraph.append(stripped)
    
    # Flush any remaining content
    if current_paragraph:
        text_blocks.append({
            "type": "text",
            "content": '\n'.join(current_paragraph),
            "line_index": line_index,
            "confidence": 0.95
        })
    
    if in_table and table_lines:
        table_html = parse_markdown_table(table_lines)
        tables.append({
            "type": "table",
            "html": table_html,
            "markdown": '\n'.join(table_lines),
            "line_index": line_index,
            "confidence": 0.90
        })
    
    return {
        "text_blocks": text_blocks,
        "tables": tables,
        "key_value_pairs": key_value_pairs
    }

def parse_markdown_table(table_lines: list) -> str:
    """Convert Markdown table to HTML"""
    if not table_lines:
        return ""
    
    html_parts = ["<table>"]
    is_header = True
    
    for line in table_lines:
        # Skip separator lines (e.g., |---|---|)
        if re.match(r'^\|[\s\-:]+\|$', line):
            is_header = False
            continue
        
        cells = [cell.strip() for cell in line.split('|')[1:-1]]  # Remove empty first/last
        
        if is_header:
            html_parts.append("<tr>")
            for cell in cells:
                html_parts.append(f"<th>{cell}</th>")
            html_parts.append("</tr>")
            is_header = False
        else:
            html_parts.append("<tr>")
            for cell in cells:
                html_parts.append(f"<td>{cell}</td>")
            html_parts.append("</tr>")
    
    html_parts.append("</table>")
    return "".join(html_parts)

def process_with_marker(file_path: str) -> Dict[str, Any]:
    """Process document with Marker backend (PDF to Markdown)
    
    Uses marker-pdf v1.10+ CLI. DPI and OCR settings are handled internally
    by marker/surya (lowres/highres DPI args removed in v1.10).
    """
    import subprocess
    import tempfile
    import shutil
    
    tmp_out_dir = tempfile.mkdtemp()
    
    try:
        import torch
        # Auto-detect GPU
        if torch.cuda.is_available():
            logger.info("GPU detected: enabling CUDA for Marker")
            os.environ["TORCH_DEVICE"] = "cuda"
        else:
            logger.info("No GPU detected: running Marker in CPU mode")
            os.environ["TORCH_DEVICE"] = "cpu"
        
        # Optimal thread count for CPU (use physical cores)
        cpu_count = os.cpu_count() or 4
        os.environ.setdefault("OMP_NUM_THREADS", str(cpu_count))
        os.environ.setdefault("MKL_NUM_THREADS", str(cpu_count))
        
        cmd = [
            "marker_single", file_path, 
            "--output_dir", tmp_out_dir,
        ]
        
        # Optimized batch size for Japanese text processing
        batch_size = os.environ.get("MARKER_BATCH_SIZE", "2")
        cmd.extend([
            "--layout_batch_size", batch_size,
            "--recognition_batch_size", batch_size,
        ])
        
        # Disable multiprocessing if specified (for stability)
        if os.environ.get("MARKER_DISABLE_MULTIPROCESSING", "false").lower() == "true":
            cmd.append("--disable_multiprocessing")
        
        device = os.environ.get("TORCH_DEVICE", "cpu")
        logger.info(f"Running Marker ({device} mode) with command: {' '.join(cmd)}")
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=1800)
        if result.returncode != 0:
            logger.error(f"Marker failed with exit code {result.returncode}")
            logger.error(f"Marker stdout: {result.stdout[-2000:]}")
            logger.error(f"Marker stderr: {result.stderr[-2000:]}")
            raise RuntimeError(f"Marker failed (exit {result.returncode}): {result.stderr[-500:] or result.stdout[-500:]}")
        logger.info(f"Marker stdout: {result.stdout[:500]}")
        
        # Find output markdown
        from pathlib import Path
        all_items = list(Path(tmp_out_dir).iterdir())
        if all_items and all_items[0].is_dir():
            all_items = list(all_items[0].iterdir())
        
        output_md_files = [f for f in all_items if f.is_file() and f.suffix == '.md']
        if not output_md_files:
            raise ValueError("Marker did not produce markdown output")
        
        with open(output_md_files[0], "r", encoding="utf-8") as f:
            markdown_text = f.read()
        
        # Parse Markdown into structured data
        parsed = parse_markdown_structure(markdown_text)
        
        # Generate HTML from text blocks
        html_parts = ["<html><body>"]
        for block in parsed["text_blocks"]:
            block_type = block.get("type", "text")
            content = block.get("content", "")
            
            if block_type.startswith("header_"):
                level = block_type.split("_")[1]
                html_parts.append(f"<h{level}>{content}</h{level}>")
            elif block_type == "table":
                # Table HTML is already in the tables array
                table_data = next((t for t in parsed["tables"] if t.get("markdown") == content), None)
                if table_data:
                    html_parts.append(table_data.get("html", ""))
            elif block_type == "list_item":
                html_parts.append(f"<li>{content}</li>")
            else:
                html_parts.append(f"<p>{content}</p>")
        html_parts.append("</body></html>")
        
        return {
            "html": "\n".join(html_parts),
            "markdown": markdown_text,
            "structured_data": {
                "pages": [{
                    "page_index": 0,
                    "text_lines": [b.get("content", "") for b in parsed["text_blocks"]],
                    "line_count": len(parsed["text_blocks"])
                }],
                "text_blocks": parsed["text_blocks"],
                "tables": parsed["tables"],
                "key_value_pairs": parsed["key_value_pairs"]
            }
        }
    finally:
        if os.path.exists(tmp_out_dir):
            shutil.rmtree(tmp_out_dir)

def process_with_mineru(file_path: str) -> Dict[str, Any]:
    """Process document with MinerU backend (PDF to Markdown)
    
    Using default settings (already optimized internally)
    """
    import subprocess
    import tempfile
    import shutil
    import glob
    
    tmp_out_dir = tempfile.mkdtemp()
    
    try:
        # Keep default settings - MinerU CLI is already optimized
        # Adding environment variables caused 32% slowdown in tests
        cmd = ["mineru", "-p", file_path, "-o", tmp_out_dir, "-b", "pipeline"]
        
        logger.info(f"Running MinerU (CPU pipeline backend) with command: {' '.join(cmd)}")
        result = subprocess.run(
            cmd, 
            capture_output=True, 
            text=True, 
            timeout=1800,
            cwd=tmp_out_dir
        )
        
        logger.info(f"MinerU return code: {result.returncode}")
        logger.info(f"MinerU stdout: {result.stdout[:500]}")
        logger.info(f"MinerU stderr: {result.stderr[:500]}")
        
        if result.returncode != 0:
            logger.error(f"MinerU full stderr: {result.stderr}")
            logger.error(f"MinerU full stdout: {result.stdout}")
            raise RuntimeError(f"MinerU failed: {result.stderr or result.stdout}")
        
        # Find markdown output
        base_name = os.path.splitext(os.path.basename(file_path))[0]
        
        # Debug: List all files in output directory
        logger.info(f"MinerU output directory: {tmp_out_dir}")
        all_files = glob.glob(os.path.join(tmp_out_dir, "**", "*"), recursive=True)
        logger.info(f"MinerU created {len(all_files)} files/dirs:")
        for f in all_files[:20]:  # Show first 20
            logger.info(f"  - {f}")
        
        search_patterns = [
            os.path.join(tmp_out_dir, f"{base_name}.md"),
            os.path.join(tmp_out_dir, "**", "*.md"),
        ]
        
        markdown_content = ""
        markdown_dir = tmp_out_dir
        for pattern in search_patterns:
            md_files = glob.glob(pattern, recursive=True)
            logger.info(f"Pattern '{pattern}' found {len(md_files)} files")
            if md_files:
                logger.info(f"Using markdown file: {md_files[0]}")
                with open(md_files[0], "r", encoding="utf-8") as f:
                    markdown_content = f.read()
                markdown_dir = os.path.dirname(md_files[0])
                break
        
        if not markdown_content:
            raise ValueError(f"MinerU did not produce markdown output. Checked patterns: {search_patterns}")
        
        # Issue #423: .md と同じ階層の images/ を収集する
        images, images_truncated = collect_vlm_images(os.path.join(markdown_dir, "images"))
        
        # Parse Markdown into structured data
        parsed = parse_markdown_structure(markdown_content)
        
        # Generate HTML from text blocks
        html_parts = ["<html><body>"]
        for block in parsed["text_blocks"]:
            block_type = block.get("type", "text")
            content = block.get("content", "")
            
            if block_type.startswith("header_"):
                level = block_type.split("_")[1]
                html_parts.append(f"<h{level}>{content}</h{level}>")
            elif block_type == "table":
                # Table HTML is already in the tables array
                table_data = next((t for t in parsed["tables"] if t.get("markdown") == content), None)
                if table_data:
                    html_parts.append(table_data.get("html", ""))
            elif block_type == "list_item":
                html_parts.append(f"<li>{content}</li>")
            else:
                html_parts.append(f"<p>{content}</p>")
        html_parts.append("</body></html>")
        
        result = {
            "html": "\n".join(html_parts),
            "markdown": markdown_content,
            "structured_data": {
                "pages": [{
                    "page_index": 0,
                    "text_lines": [b.get("content", "") for b in parsed["text_blocks"]],
                    "line_count": len(parsed["text_blocks"])
                }],
                "text_blocks": parsed["text_blocks"],
                "tables": parsed["tables"],
                "key_value_pairs": parsed["key_value_pairs"]
            }
        }
        if images:
            result["images"] = images
        if images_truncated:
            result["images_truncated"] = True

        return result
    finally:
        if os.path.exists(tmp_out_dir):
            shutil.rmtree(tmp_out_dir)

def process_with_paddleocr_vl(file_path: str) -> Dict[str, Any]:
    """Process document with PaddleOCR-VL backend (GPU)"""
    output = model_engine.predict(file_path)
    
    structured_data = {
        "pages": [],
        "tables": [],
        "key_value_pairs": [],
        "text_blocks": [],
        "layout_info": []
    }
    
    for idx, res in enumerate(output):
        if not isinstance(res, dict):
            continue
        
        page_data = {"page_index": idx, "elements": []}
        
        if 'layout_det_res' in res and res['layout_det_res']:
            layout_res = res['layout_det_res']
            if 'boxes' in layout_res:
                for box in layout_res['boxes']:
                    layout_info = {
                        "type": box.get('label', 'unknown'),
                        "bbox": [float(c) for c in box.get('coordinate', [])],
                        "confidence": float(box.get('score', 0.0))
                    }
                    structured_data["layout_info"].append(layout_info)
        
        if 'table_res_list' in res and res['table_res_list']:
            for table_idx, table in enumerate(res['table_res_list']):
                table_data = {
                    "page": idx,
                    "table_index": table_idx,
                    "bbox": table.get('bbox', []) if isinstance(table, dict) else [],
                    "html": table.get('html', '') if isinstance(table, dict) else ''
                }
                structured_data["tables"].append(table_data)
        
        if 'parsing_res_list' in res:
            for item in res['parsing_res_list']:
                item_str = str(item)
                
                label = None
                bbox = []
                content = ""
                
                if 'label:' in item_str:
                    label_start = item_str.find('label:') + 6
                    label_end = item_str.find('\n', label_start)
                    label = item_str[label_start:label_end].strip()
                
                if 'content:' in item_str:
                    content_start = item_str.find('content:') + 8
                    content_end = item_str.find('\n#################', content_start)
                    if content_end == -1:
                        content_end = len(item_str)
                    content = item_str[content_start:content_end].strip()
                
                if content:
                    text_block = {
                        "type": label or "text",
                        "bbox": bbox,
                        "content": content
                    }
                    structured_data["text_blocks"].append(text_block)
                    
                    lines = content.split('\n')
                    for line in lines:
                        if ':' in line or '：' in line:
                            parts = line.replace('：', ':').split(':', 1)
                            if len(parts) == 2:
                                key = parts[0].strip()
                                value = parts[1].strip()
                                if key and value:
                                    structured_data["key_value_pairs"].append({
                                        "key": key,
                                        "value": value,
                                        "page": idx
                                    })
        
        structured_data["pages"].append(page_data)

    markdown_content, html_content = build_markdown_and_html(structured_data)

    return {
        "html": html_content,
        "markdown": markdown_content,
        "structured_data": structured_data
    }


def build_markdown_and_html(structured_data: Dict[str, Any]) -> tuple[str, str]:
    """structured_data から markdown と html を組み立てる。"""
    markdown_parts = []
    html_parts = ["<html><body>"]

    for block in structured_data["text_blocks"]:
        markdown_parts.append(f"## {block['type']}\n\n{block['content']}\n")
        html_parts.append(f"<div class='text-block' data-type='{block['type']}'><p>{block['content']}</p></div>")

    for table in structured_data["tables"]:
        if table.get('html'):
            markdown_parts.append(f"\n### Table {table['table_index']}\n\n")
            markdown_parts.append(table['html'])
            html_parts.append(table['html'])

    html_parts.append("</body></html>")

    return "\n".join(markdown_parts), "\n".join(html_parts)

def process_with_paddleocr_vl_cpu(file_path: str) -> Dict[str, Any]:
    """Process document with PaddleOCR-VL-1.6 via PaddlePaddle CPU

    Uses the same PaddleOCRVL.predict() pipeline as the GPU path.
    """
    return process_with_paddleocr_vl(file_path)

def _detect_text_tables(lines: list[str]) -> list[dict]:
    """Detect simple whitespace-separated columnar tables in plain text lines.

    PaddleOCR-VL outputs spatial-preserving plain text where tables appear as
    consecutive lines with consistent whitespace-separated fields.

    Returns list of table dicts with keys: header, rows, html, line_start, line_end.
    """
    tables = []
    i = 0
    while i < len(lines):
        stripped = lines[i].strip()
        if not stripped or len(stripped) < 2:
            i += 1
            continue

        # Detect table-like row: 2+ whitespace-separated fields
        fields = re.split(r'\s{2,}', stripped)
        if len(fields) < 2:
            i += 1
            continue

        # Collect consecutive table-like rows with same field count
        group = [fields]
        start = i
        j = i + 1
        while j < len(lines):
            next_stripped = lines[j].strip()
            if not next_stripped or len(next_stripped) < 2:
                j += 1
                continue
            next_fields = re.split(r'\s{2,}', next_stripped)
            if len(next_fields) >= 2:
                group.append(next_fields)
                j += 1
            else:
                break

        if len(group) >= 2:  # Need at least header + 1 data row
            # Normalize: use first row as header, rest as data
            header = group[0]
            data_rows = group[1:]

            # Build HTML table
            html = '<table>'
            if header:
                html += '<tr>' + ''.join(f'<th>{h}</th>' for h in header) + '</tr>'
            for row in data_rows:
                html += '<tr>' + ''.join(f'<td>{c}</td>' for c in row) + '</tr>'
            html += '</table>'

            tables.append({
                "header": header,
                "rows": data_rows,
                "html": html,
                "markdown": '\n'.join(lines[start:j]),
                "line_start": start,
                "line_end": j - 1,
                "confidence": 0.90,
            })

        i = j

    return tables

def _truncate_at_repeating_garbage(text: str, max_repeat: int = 10) -> str:
    """Truncate text when the same single non-alphanumeric character repeats excessively.

    VLM models (especially when using MLX-VLM) may continue generating filler
    characters (e.g. '※', '_', '-', '*') after the actual content ends.
    This function truncates at the first position where a single non-alpha char
    repeats consecutively for more than max_repeat lines.
    """
    lines = text.split('\n')
    current_char = None
    count = 0
    for i, line in enumerate(lines):
        stripped = line.strip()
        # Detect single repeating character lines: "___", "***", "   ", "※※※", etc.
        is_repeating = (
            len(stripped) >= 1
            and len(set(stripped)) == 1
            and not stripped[0].isalpha()
        )
        if is_repeating:
            ch = stripped[0]
            if ch == current_char:
                count += 1
                if count >= max_repeat:
                    return '\n'.join(lines[:i - max_repeat + 1])
            else:
                current_char = ch
                count = 1
        else:
            current_char = None
            count = 0
    return text

def process_with_paddleocr_vl_mlx(file_path: str) -> Dict[str, Any]:
    """Process document with PaddleOCR-VL via MLX-VLM (Apple Silicon, Metal-accelerated)

    Calls MLX-VLM generate() with prompt "OCR:" and parses the plain-text
    OCR output into the same structured format as other backends.

    MLX-VLM generate() returns a GenerationResult dataclass with .text attribute.
    The PaddleOCR-VL model with prompt "OCR:" outputs plain text preserving
    the document's spatial layout (line breaks, spacing).

    PDF files are converted to PNG images first (MLX-VLM only accepts image formats).
    """
    from mlx_vlm import generate
    from mlx_vlm.prompt_utils import apply_chat_template

    engine_data = model_engine
    model = engine_data["model"]
    processor = engine_data["processor"]

    prompt = os.environ.get("MLX_OCR_PROMPT", "OCR:")
    max_tokens = int(os.environ.get("MLX_MAX_TOKENS", "2048"))
    temperature = float(os.environ.get("MLX_TEMPERATURE", "0.0"))

    # MLX-VLM only accepts image formats. Convert PDF to image if needed.
    actual_path = file_path
    tmp_png = None
    if Path(file_path).suffix.lower() == '.pdf':
        import fitz
        import io as io_mod
        from PIL import Image
        doc = fitz.open(file_path)
        page = doc[0]
        pix = page.get_pixmap(matrix=fitz.Matrix(2, 2))
        img_data = pix.tobytes("png")
        doc.close()
        with tempfile.NamedTemporaryFile(delete=False, suffix='.png') as tmp:
            tmp.write(img_data)
            tmp_png = tmp.name
        actual_path = tmp_png
        logger.info(f"Converted PDF page 1 to PNG for MLX processing: {tmp_png}")

    try:
        formatted_prompt = apply_chat_template(
            processor, model.config, prompt, num_images=1
        )

        logger.info(f"Running MLX-VLM generate with prompt='{prompt}', max_tokens={max_tokens}")
        output = generate(
            model, processor, formatted_prompt,
            image=[actual_path],
            max_tokens=max_tokens,
            temperature=temperature,
            verbose=False,
        )

        # generate() returns GenerationResult dataclass (mlx-vlm >= 0.6.0)
        text = output.text if hasattr(output, "text") else str(output)

        # Post-process: truncate at repeating single-character garbage
        # (VLM may continue generating filler after content ends)
        text = _truncate_at_repeating_garbage(text)

        logger.info(f"MLX-VLM output ({len(text)} chars)")

        # Parse plain-text OCR output: each non-empty line is a text block.
        # PaddleOCR-VL outputs spatial-preserving plain text, not markdown.
        text_lines = []
        text_blocks = []
        key_value_pairs = []
        tables = []
        html_parts = ["<html><body>"]

        for idx, line in enumerate(text.split('\n')):
            stripped = line.strip()
            # Skip empty lines, whitespace-only, and spatial padding (single chars)
            if not stripped or len(stripped) < 2:
                continue

            # Skip separator lines (all underscores/dashes)
            if re.match(r'^[_\-]{3,}$', stripped):
                continue

            text_lines.append(stripped)
            html_parts.append(f"<p>{stripped}</p>")

            text_blocks.append({
                "type": "text",
                "content": stripped,
                "confidence": 0.95,
                "line_index": idx,
            })

            # Extract key-value pairs from lines containing colons or yen signs
            if ':' in stripped or '：' in stripped:
                parts = stripped.replace('：', ':').split(':', 1)
                if len(parts) == 2:
                    key = parts[0].strip()
                    value = parts[1].strip()
                    if key and value:
                        key_value_pairs.append({
                            "key": key,
                            "value": value,
                            "confidence": 0.92,
                            "line_index": idx,
                        })
            elif stripped.startswith('¥') or stripped.startswith('\\'):
                # Currency amounts — treat as kv with context from previous line
                prev_line = text_lines[-2] if len(text_lines) > 1 else ""
                key_value_pairs.append({
                    "key": prev_line if prev_line else "amount",
                    "value": stripped,
                    "confidence": 0.90,
                    "line_index": idx,
                })

        # Detect text-based tables (whitespace-separated columnar data)
        tables = _detect_text_tables(text_lines)
        for tbl in tables:
            html_parts.append(tbl["html"])
            text_blocks.append({
                "type": "table",
                "content": tbl["markdown"],
                "confidence": tbl["confidence"],
                "line_index": tbl["line_start"],
            })

        html_parts.append("</body></html>")

        return {
            "html": "\n".join(html_parts),
            "markdown": "\n\n".join(text_lines),
            "structured_data": {
                "pages": [{
                    "page_index": 0,
                    "text_lines": text_lines,
                    "line_count": len(text_lines)
                }],
                "text_blocks": text_blocks,
                "tables": tables,
                "key_value_pairs": key_value_pairs
            }
        }
    finally:
        if tmp_png and os.path.exists(tmp_png):
            os.unlink(tmp_png)

@app.post("/extract/structured")
async def extract_structured(file: UploadFile = File(...)):
    """
    Unified structured text extraction endpoint
    Works consistently regardless of underlying VLM backend
    """
    if model_type is None:
        raise HTTPException(
            status_code=503,
            detail=f"VLM backend not available. Error: {initialization_error}"
        )
    
    tmp_path = None
    try:
        # Save uploaded file
        with tempfile.NamedTemporaryFile(delete=False, suffix=Path(file.filename).suffix) as tmp:
            content = await file.read()
            tmp.write(content)
            tmp_path = tmp.name

        start_time = time.time()
        logger.info(f"Processing file: {file.filename} with {model_type}")
        
        # Process with appropriate backend in a thread pool so synchronous
        # subprocess / blocking calls do not starve the async event loop.
        # Without this, health checks time out while a long PDF task runs.
        if model_type == "paddleocr-vl":
            result = await asyncio.to_thread(process_with_paddleocr_vl, tmp_path)
        elif model_type == "paddleocr-vl-cpu":
            result = await asyncio.to_thread(process_with_paddleocr_vl_cpu, tmp_path)
        elif model_type == "paddleocr-vl-mlx":
            result = await asyncio.to_thread(process_with_paddleocr_vl_mlx, tmp_path)
        elif model_type == "marker":
            result = await asyncio.to_thread(process_with_marker, tmp_path)
        elif model_type == "mineru":
            result = await asyncio.to_thread(process_with_mineru, tmp_path)
        else:  # paddleocr
            result = await asyncio.to_thread(process_with_paddleocr, tmp_path)
        
        processing_time_s = time.time() - start_time
        logger.info(f"✅ Processing completed in {processing_time_s:.2f}s")

        response_body = {
            "success": True,
            "html": result["html"],
            "markdown": result["markdown"],
            "structured_data": result["structured_data"],
            "confidence": result.get("confidence"),  # Add confidence to response
            "processing_time_s": processing_time_s,
            "model": model_type,
            "device": "Metal/ANE" if model_type == "paddleocr-vl-mlx" else os.environ.get("PADDLEOCR_DEVICE", "cpu")
        }

        # Issue #423: MinerU が切り出した画像を下流で保存できるよう、base64 で渡す。
        if result.get("images"):
            response_body["images"] = result["images"]
        if result.get("images_truncated"):
            response_body["images_truncated"] = True

        return response_body
        
    except Exception as e:
        logger.error(f"Error during processing: {e}", exc_info=True)
        raise HTTPException(status_code=500, detail=str(e))
    finally:
        if tmp_path and os.path.exists(tmp_path):
            os.unlink(tmp_path)

@app.get("/")
async def root():
    """Root endpoint with API information"""
    return {
        "name": "Unified VLM API",
        "version": "1.0.0",
        "model": model_type,
        "status": "available" if model_engine else "unavailable",
        "endpoints": {
            "health": "/health",
            "extract": "/extract/structured",
            "docs": "/docs"
        }
    }
