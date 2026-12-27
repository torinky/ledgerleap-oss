"""
Hardware detection for VLM backend selection.

Provides a single `detect()` call that returns a typed hardware profile.
The caller (unified_api.py startup) uses this to decide which backend to
initialize — or to refuse startup if the hardware is insufficient.

Detection sources (in priority order):
  RAM   → cgroup v2 memory.max → cgroup v1 memory.limit_in_bytes → os.sysconf
  GPU   → torch.cuda.is_available() → nvidia-smi
  VRAM  → torch.cuda.get_device_properties(0) → nvidia-smi
  Metal → import mlx_vlm (Apple Silicon GPU)
  Platform → platform.system(), platform.processor()
"""

from __future__ import annotations

import logging
import os
import platform
import re
import struct
import subprocess
from dataclasses import dataclass, field
from typing import Optional

logger = logging.getLogger(__name__)

# ---------------------------------------------------------------------------
# Backend hardware requirements (CPU / RAM minimums)
# ---------------------------------------------------------------------------

REQUIREMENTS = {
    "paddleocr": {
        "min_ram_gb": 2,
        "gpu_required": False,
        "vram_gb": 0,
        "mac_ok": True,
        "description": "PaddleOCR (OCR-only, lightweight)",
    },
    "paddleocr-vl": {
        "min_ram_gb": 8,
        "gpu_required": True,
        "vram_gb": 8,
        "mac_ok": False,
        "description": "PaddleOCR-VL (GPU, CUDA)",
    },
    "paddleocr-vl-cpu": {
        "min_ram_gb": 8,
        "gpu_required": False,
        "vram_gb": 0,
        "mac_ok": False,  # needs PaddlePaddle CPU binary, Linux-only in Docker
        "description": "PaddleOCR-VL-CPU (PaddlePaddle CPU binary)",
    },
    "paddleocr-vl-mlx": {
        "min_ram_gb": 8,
        "gpu_required": True,  # Apple Metal GPU
        "vram_gb": 0,  # unified memory — no discrete VRAM
        "mac_ok": True,
        "description": "PaddleOCR-VL via MLX-VLM (Apple Silicon Metal)",
    },
    "marker": {
        "min_ram_gb": 12,  # empirical: 320 KB PDF used ~14 GB peak on CPU
        "gpu_recommended": True,
        "vram_gb": 5,  # GPU VRAM per worker
        "mac_ok": True,
        "description": "Marker PDF→Markdown (GPU recommended, CPU slow)",
    },
    "mineru": {
        "min_ram_gb": 16,  # MinerU official recommendation
        "min_ram_hard": 12,  # absolute minimum observed
        "gpu_required": False,  # pipeline backend runs on CPU
        "vram_gb": 0,
        "mac_ok": True,
        "description": "MinerU pipeline (CPU, high accuracy)",
    },
}

# ---------------------------------------------------------------------------
# Data types
# ---------------------------------------------------------------------------


@dataclass
class SystemProfile:
    sys_ram_gb: float
    platform: str  # "Linux", "Darwin"
    processor: str  # "arm", "x86_64", ...
    is_apple_silicon: bool  # macOS + ARM (native)
    is_apple_silicon_host: bool  # Apple Silicon HOST (detected via /proc/cpuinfo in Docker)
    gpu_available: bool
    vram_gb: float
    metal_available: bool
    metal_unavailable_reason: str = ""  # why Metal is unavailable (empty if available)
    cgroup_memory_limit_gb: Optional[float] = None
    warnings: list[str] = field(default_factory=list)


@dataclass
class BackendDecision:
    backend: str  # final selected backend identifier
    fallback_from: Optional[str] = None  # original VLM_MODEL that was overridden
    refuse: bool = False
    refuse_reason: str = ""
    warnings: list[str] = field(default_factory=list)


# ---------------------------------------------------------------------------
# RAM detection
# ---------------------------------------------------------------------------


def _detect_ram_gb() -> float:
    """Detect total system RAM in GB (host → Docker limit → actual)."""

    # 1) Docker cgroup v2
    for path in ("/sys/fs/cgroup/memory.max",):
        try:
            with open(path) as fh:
                val = fh.read().strip()
            if val not in ("max", ""):
                gb = int(val) / (1024**3)
                if gb > 0:
                    return gb
        except (FileNotFoundError, PermissionError, ValueError):
            pass

    # 2) Docker cgroup v1
    for path in ("/sys/fs/cgroup/memory/memory.limit_in_bytes",):
        try:
            with open(path) as fh:
                val = fh.read().strip()
            gb = int(val) / (1024**3)
            if 0 < gb < 1_000_000:  # huge value = no limit (T container, ~1 EB)
                return gb
        except (FileNotFoundError, PermissionError, ValueError):
            pass

    # 3) /proc/meminfo (Linux)
    try:
        with open("/proc/meminfo") as fh:
            for line in fh:
                if line.startswith("MemTotal:"):
                    kb = int(re.findall(r"\d+", line)[0])
                    return kb / (1024**2)
    except (FileNotFoundError, PermissionError):
        pass

    # 4) sysctl (macOS)
    try:
        result = subprocess.run(
            ["sysctl", "-n", "hw.memsize"], capture_output=True, text=True, timeout=5
        )
        if result.returncode == 0 and result.stdout.strip():
            return int(result.stdout.strip()) / (1024**3)
    except (FileNotFoundError, subprocess.TimeoutExpired):
        pass

    # 5) os.sysconf (fallback, unreliable in containers)
    try:
        return os.sysconf("SC_PAGE_SIZE") * os.sysconf("SC_PHYS_PAGES") / (1024**3)
    except (ValueError, AttributeError):
        pass

    logger.warning("Could not detect RAM — assuming 4 GB")
    return 4.0


def _detect_cgroup_memory_limit_gb() -> Optional[float]:
    """Return Docker memory limit if set, None if unlimited."""
    for path in ("/sys/fs/cgroup/memory.max",):
        try:
            with open(path) as fh:
                val = fh.read().strip()
            if val not in ("max", ""):
                return int(val) / (1024**3)
        except (FileNotFoundError, PermissionError, ValueError):
            pass

    for path in ("/sys/fs/cgroup/memory/memory.limit_in_bytes",):
        try:
            with open(path) as fh:
                val = fh.read().strip()
            gb = int(val) / (1024**3)
            if 0 < gb < 1_000_000:
                return gb
        except (FileNotFoundError, PermissionError, ValueError):
            pass

    return None


# ---------------------------------------------------------------------------
# GPU / VRAM detection
# ---------------------------------------------------------------------------


def _detect_gpu() -> tuple[bool, float]:
    """Detect CUDA GPU and VRAM. Returns (gpu_available, vram_gb)."""
    # torch.cuda
    try:
        import torch
        if torch.cuda.is_available():
            vram = torch.cuda.get_device_properties(0).total_memory / (1024**3)
            logger.info(f"CUDA GPU detected via torch: {vram:.1f} GB VRAM")
            return True, vram
    except ImportError:
        pass
    except Exception as exc:
        logger.debug(f"torch.cuda check failed: {exc}")

    # nvidia-smi fallback
    try:
        result = subprocess.run(
            ["nvidia-smi", "--query-gpu=memory.total", "--format=csv,noheader,nounits"],
            capture_output=True, text=True, timeout=10,
        )
        if result.returncode == 0 and result.stdout.strip():
            vram_mb = float(result.stdout.strip().split("\n")[0])
            logger.info(f"CUDA GPU detected via nvidia-smi: {vram_mb / 1024:.1f} GB VRAM")
            return True, vram_mb / 1024
    except (FileNotFoundError, subprocess.TimeoutExpired, ValueError, IndexError):
        pass

    return False, 0.0


def _detect_apple_silicon_host() -> bool:
    """Detect if running on Apple Silicon HOST (even from inside Docker).

    Docker Desktop on macOS runs inside a Linux VM, so `platform.system()=='Darwin'`
    is never true inside containers.  However `/proc/cpuinfo` shows the host CPU:
    Apple's ARM implementer ID is 0x61 ('a').
    """
    try:
        with open("/proc/cpuinfo") as fh:
            for line in fh:
                if line.startswith("CPU implementer") and "0x61" in line:
                    return True
    except (FileNotFoundError, PermissionError):
        pass
    return False


def _detect_metal() -> tuple[bool, str]:
    """Detect Apple Metal GPU. Returns (available, reason_if_unavailable).

    Metal is ONLY accessible when running natively on macOS (platform.system()=='Darwin').
    Inside Docker Desktop on Mac, the container runs in a Linux VM and cannot access
    Metal — even though the host is Apple Silicon.
    """
    reason = ""

    # Case 1: native macOS — Metal may be available
    if platform.system() == "Darwin":
        try:
            import mlx_vlm  # noqa: F401
            logger.info("Apple Metal GPU detected (mlx-vlm available, native macOS)")
            return True, ""
        except ImportError:
            reason = "mlx-vlm not installed. Run: pip install mlx-vlm"
            logger.info("Metal unavailable: %s", reason)
            return False, reason
        except Exception as exc:
            reason = f"mlx-vlm check failed: {exc}"
            logger.info("Metal unavailable: %s", reason)
            return False, reason

    # Case 2: inside Docker on Apple Silicon host — Metal unreachable through Linux VM
    if _detect_apple_silicon_host():
        reason = (
            "Apple Silicon host detected, but Metal is unavailable inside Docker: "
            "Docker Desktop runs in a Linux VM which cannot access the host Metal API. "
            "Use paddleocr-vl-mlx directly on macOS host (not in Docker), or use "
            "paddleocr (OCR-only) in this container."
        )
        logger.info("Metal unavailable (Apple Silicon host in Docker): %s", reason[:120])
        return False, reason

    # Case 3: non-Apple platform — Metal not applicable
    return False, ""


# ---------------------------------------------------------------------------
# Main detection entry point
# ---------------------------------------------------------------------------


def detect() -> SystemProfile:
    """Run full hardware detection and return a SystemProfile."""

    is_mac = platform.system() == "Darwin"
    is_arm = platform.processor() == "arm"
    apple_silicon = is_mac and is_arm
    apple_silicon_host = apple_silicon or _detect_apple_silicon_host()

    ram_gb = _detect_ram_gb()
    cgroup_limit = _detect_cgroup_memory_limit_gb()
    gpu, vram = _detect_gpu()
    metal, metal_reason = _detect_metal()

    # Build human-readable summary
    ram_source = "cgroup (Docker limit)" if cgroup_limit else "system"
    effective_ram = min(ram_gb, cgroup_limit) if cgroup_limit else ram_gb

    logger.info("=" * 80)
    logger.info("Hardware Detection Results")
    logger.info("=" * 80)
    logger.info("  Platform:      %s / %s", platform.system(), platform.processor())
    logger.info("  Native macOS:  %s", "Yes" if apple_silicon else "No")
    logger.info("  Apple Silicon: %s (host)", "Yes" if apple_silicon_host else "No")
    logger.info("  Total RAM:     %.1f GB (%s)", ram_gb, ram_source)
    if cgroup_limit:
        logger.info("  Docker limit:  %.1f GB", cgroup_limit)
    logger.info("  Effective RAM: %.1f GB", effective_ram)
    if gpu:
        logger.info("  GPU (CUDA):    Yes (%.1f GB VRAM)", vram)
    else:
        logger.info("  GPU (CUDA):    None")
    if metal:
        logger.info("  Metal (MLX):   Yes")
    elif metal_reason:
        logger.info("  Metal (MLX):   No — %s", metal_reason)
    else:
        logger.info("  Metal (MLX):   No")
    logger.info("=" * 80)

    return SystemProfile(
        sys_ram_gb=ram_gb,
        platform=platform.system(),
        processor=platform.processor(),
        is_apple_silicon=apple_silicon,
        is_apple_silicon_host=apple_silicon_host,
        gpu_available=gpu,
        vram_gb=vram,
        metal_available=metal,
        metal_unavailable_reason=metal_reason,
        cgroup_memory_limit_gb=cgroup_limit,
    )


# ---------------------------------------------------------------------------
# Backend resolution
# ---------------------------------------------------------------------------


def resolve_backend(
    requested_model: str,
    hw: SystemProfile,
) -> BackendDecision:
    """Given requested VLM_MODEL and hardware profile, decide the backend.

    Returns BackendDecision with either a valid backend or a refusal.
    """
    requested = requested_model.lower()
    effective_ram = min(hw.sys_ram_gb, hw.cgroup_memory_limit_gb) if hw.cgroup_memory_limit_gb else hw.sys_ram_gb

    # ── auto ────────────────────────────────────────────────────────
    if requested == "auto":
        # Best-fit selection
        if hw.metal_available and effective_ram >= 8:
            logger.info("auto → paddleocr-vl-mlx (Apple Silicon + Metal, %.1f GB RAM)", effective_ram)
            return BackendDecision(backend="paddleocr-vl-mlx")
        if hw.gpu_available and hw.vram_gb >= 8 and effective_ram >= 8:
            logger.info("auto → paddleocr-vl (CUDA GPU, %.1f GB VRAM)", hw.vram_gb)
            return BackendDecision(backend="paddleocr-vl")
        if hw.gpu_available and hw.vram_gb < 8:
            logger.info("auto → paddleocr (GPU too small: %.1f GB VRAM, need ≥8 GB for VL)", hw.vram_gb)
            return BackendDecision(backend="paddleocr", warnings=[
                f"GPU detected but only {hw.vram_gb:.1f} GB VRAM (VL needs ≥8 GB). Using OCR-only backend."
            ])
        # CPU fallback
        logger.info("auto → paddleocr (CPU, %.1f GB RAM)", effective_ram)
        return BackendDecision(backend="paddleocr")

    # ── explicit model checks ───────────────────────────────────────
    req = REQUIREMENTS.get(requested)
    if req is None:
        return BackendDecision(
            backend="paddleocr",
            fallback_from=requested,
            warnings=[f"Unknown VLM_MODEL '{requested}' — falling back to paddleocr"],
        )

    # GPU-required backends
    if req.get("gpu_required"):
        if requested == "paddleocr-vl-mlx":
            if not hw.metal_available:
                reason = hw.metal_unavailable_reason or "mlx-vlm not available"
                return BackendDecision(
                    backend="paddleocr",
                    fallback_from=requested,
                    refuse=True,
                    refuse_reason=reason,
                )
        elif requested == "paddleocr-vl":
            if not hw.gpu_available:
                return BackendDecision(
                    backend="paddleocr",
                    fallback_from=requested,
                    refuse=True,
                    refuse_reason=f"{requested} requires CUDA GPU — none detected.",
                )
            if hw.vram_gb < req["vram_gb"]:
                return BackendDecision(
                    backend="paddleocr",
                    fallback_from=requested,
                    refuse=True,
                    refuse_reason=f"{requested} requires ≥{req['vram_gb']} GB VRAM, but only {hw.vram_gb:.1f} GB available.",
                )

    # Mac compatibility check
    if hw.is_apple_silicon and not req.get("mac_ok"):
        if requested == "paddleocr-vl-cpu":
            return BackendDecision(
                backend="paddleocr",
                fallback_from=requested,
                refuse=True,
                refuse_reason=f"{requested} not supported on Apple Silicon in Docker. Use paddleocr-vl-mlx instead.",
            )

    # RAM check (all backends)
    min_ram = req.get("min_ram_hard", req["min_ram_gb"])
    if effective_ram < min_ram:
        refuse = True
        msg = (
            f"{requested} requires ≥{req['min_ram_gb']} GB RAM "
            f"(minimum: {min_ram} GB), but only {effective_ram:.1f} GB available."
        )
        # For marker/mineru, fall back to paddleocr (container stays healthy,
        # but PDF processing is unavailable — image OCR still works)
        if requested in ("marker", "mineru"):
            return BackendDecision(
                backend="paddleocr",
                fallback_from=requested,
                warnings=[msg, f"Falling back to paddleocr (OCR-only). PDF processing unavailable."],
            )
        return BackendDecision(backend=requested, refuse=True, refuse_reason=msg)

    # Soft warnings
    warnings: list[str] = []
    if requested == "marker" and not hw.gpu_available:
        warnings.append(
            f"marker is GPU-first — CPU processing will be very slow "
            f"({effective_ram:.1f} GB RAM). Consider using mineru for PDFs."
        )
    if requested == "mineru" and effective_ram < req["min_ram_gb"]:
        warnings.append(
            f"MinerU recommends ≥{req['min_ram_gb']} GB RAM, "
            f"you have {effective_ram:.1f} GB. Processing may be slow."
        )

    return BackendDecision(backend=requested, warnings=warnings)
