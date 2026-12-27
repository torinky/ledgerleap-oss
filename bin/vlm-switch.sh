#!/bin/bash
# VLM Model Switcher
# Easily switch between PaddleOCR models

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
ENV_FILE="$PROJECT_ROOT/.env"

# Color codes
GREEN='\033[0;32m'
BLUE='\033[0;34m'
YELLOW='\033[1;33m'
RED='\033[0;31m'
NC='\033[0m' # No Color

PURPLE='\033[0;35m'

show_usage() {
    echo "Usage: $0 [paddleocr-v6|paddleocr|paddleocr-vl|paddleocr-vl-cpu|marker|mineru|status]"
    echo ""
    echo "Commands:"
    echo "  paddleocr-v6      Switch to PaddleOCR 3.7.0 PP-OCRv6 (new, v3 API)"
    echo "  paddleocr         Switch to PaddleOCR 2.7.3 PP-OCRv4 (legacy, v2 API)"
    echo "  paddleocr-vl      Switch to PaddleOCR-VL 0.9B (GPU, experimental)"
    echo "  paddleocr-vl-cpu  Switch to PaddleOCR-VL 0.9B (CPU)"
    echo "  marker            Switch to Marker (PDF to Markdown)"
    echo "  mineru            Switch to MinerU (PDF to Markdown)"
    echo "  status            Show current VLM model configuration"
    echo ""
    echo "Examples:"
    echo "  $0 paddleocr-v6   # PP-OCRv6 (latest)"
    echo "  $0 paddleocr      # PP-OCRv4 (legacy)"
    echo "  $0 paddleocr-vl"
    echo "  $0 marker"
    echo "  $0 status"
}

get_current_model() {
    if [ -f "$ENV_FILE" ]; then
        grep "^VLM_MODEL=" "$ENV_FILE" | cut -d'=' -f2 || echo "paddleocr"
    else
        echo "paddleocr"
    fi
}

show_status() {
    local current_model=$(get_current_model)
    
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "  VLM Model Configuration Status"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    
    if [ "$current_model" = "paddleocr-v6" ]; then
        echo -e "  Current Model: ${GREEN}PaddleOCR 3.7.0 PP-OCRv6${NC} (v3 API)"
        echo "  Context: ./docker/paddle"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: runc (CPU)"
        echo "  Status: ✅ Latest"
    elif [ "$current_model" = "paddleocr" ]; then
        echo -e "  Current Model: ${GREEN}PaddleOCR 2.7.3 PP-OCRv4${NC} (legacy, v2 API)"
        echo "  Context: ./docker/paddle"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: runc (CPU)"
        echo "  Status: ✅ Legacy (stable)"
    elif [ "$current_model" = "paddleocr-vl" ]; then
        echo -e "  Current Model: ${BLUE}PaddleOCR-VL 0.9B${NC} (GPU, experimental)"
        echo "  Context: ./docker/paddleocr-vl"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: nvidia (GPU required)"
        echo "  Status: 🧪 Experimental (GPU required)"
    elif [ "$current_model" = "paddleocr-vl-cpu" ]; then
        echo -e "  Current Model: ${BLUE}PaddleOCR-VL 0.9B${NC} (CPU)"
        echo "  Context: ./docker/paddle"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: runc (CPU)"
        echo "  Status: 🧪 Experimental (CPU mode)"
    elif [ "$current_model" = "marker" ]; then
        echo -e "  Current Model: ${YELLOW}Marker${NC} (PDF to Markdown)"
        echo "  Context: ./docker/marker"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: runc (CPU)"
        echo "  Status: 📄 PDF Specialized"
    elif [ "$current_model" = "mineru" ]; then
        echo -e "  Current Model: ${PURPLE}MinerU${NC} (PDF to Markdown)"
        echo "  Context: ./docker/mineru"
        echo "  Port: 8001 -> 8000"
        echo "  Runtime: runc (CPU)"
        echo "  Status: 📄 PDF Specialized"
    else
        echo -e "  Current Model: ${RED}Unknown ($current_model)${NC}"
    fi
    
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
}

switch_model() {
    local target_model="$1"
    
    case "$target_model" in
        paddleocr-v6)
            echo -e "${GREEN}Switching to PaddleOCR 3.7.0 PP-OCRv6 (v3 API)${NC}"
            
            if [ -f "$ENV_FILE" ]; then
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=paddleocr/' "$ENV_FILE"
                sed -i.bak 's/^VLM_PADDLEOCR_MODEL=.*/VLM_PADDLEOCR_MODEL=paddleocr/' "$ENV_FILE" 2>/dev/null || echo "VLM_PADDLEOCR_MODEL=paddleocr" >> "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_VERSION=.*/PADDLEOCR_VERSION=3.7.0/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_VERSION=3.7.0" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/paddle/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=cpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=cpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=runc/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=runc" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi
            
            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=paddleocr (v3 API via PADDLEOCR_VERSION=3.7.0)"
            echo "   VLM_SERVICE_CONTEXT=./docker/paddle"
            echo "   PADDLEOCR_DEVICE=cpu"
            echo "   VLM_RUNTIME=runc (CPU mode)"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to PaddleOCR PP-OCRv6 and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;
            
        paddleocr)
            echo -e "${GREEN}Switching to PaddleOCR 2.7.3 PP-OCRv4 (legacy, v2 API)${NC}"
            
            if [ -f "$ENV_FILE" ]; then
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=paddleocr/' "$ENV_FILE"
                sed -i.bak 's/^VLM_PADDLEOCR_MODEL=.*/VLM_PADDLEOCR_MODEL=paddleocr/' "$ENV_FILE" 2>/dev/null || echo "VLM_PADDLEOCR_MODEL=paddleocr" >> "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_VERSION=.*/PADDLEOCR_VERSION=2.7.3/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_VERSION=2.7.3" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/paddle/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=cpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=cpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=runc/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=runc" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi
            
            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=paddleocr (v2 API via PADDLEOCR_VERSION=2.7.3)"
            echo "   VLM_SERVICE_CONTEXT=./docker/paddle"
            echo "   PADDLEOCR_DEVICE=cpu"
            echo "   VLM_RUNTIME=runc (CPU mode)"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to PaddleOCR PP-OCRv4 (legacy) and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;
            
        paddleocr-vl)
            echo -e "${BLUE}Switching to PaddleOCR-VL 0.9B (experimental)${NC}"
            echo -e "${YELLOW}⚠️  Warning: This is an experimental feature (requires NVIDIA GPU)${NC}"
            
            # Check if nvidia runtime is available
            if ! docker info 2>/dev/null | grep -q 'nvidia'; then
                echo -e "${RED}Error: NVIDIA Container Toolkit not detected${NC}"
                echo "Install: https://docs.nvidia.com/datacenter/cloud-native/container-toolkit/latest/install-guide.html"
                exit 1
            fi
            
            if [ -f "$ENV_FILE" ]; then
                # Update existing .env
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=paddleocr-vl/' "$ENV_FILE"
                sed -i.bak '/^PADDLEOCR_VERSION=/d' "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/paddleocr-vl/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=gpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=gpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=nvidia/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=nvidia" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=all/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=all" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi
            
            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=paddleocr-vl"
            echo "   VLM_SERVICE_CONTEXT=./docker/paddleocr-vl"
            echo "   PADDLEOCR_DEVICE=gpu (GPU required)"
            echo "   VLM_RUNTIME=nvidia"
            echo "   NVIDIA_VISIBLE_DEVICES=all"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to PaddleOCR-VL and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;
            
        paddleocr-vl-cpu)
            echo -e "${BLUE}Switching to PaddleOCR-VL 0.9B (CPU mode)${NC}"

            if [ -f "$ENV_FILE" ]; then
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=paddleocr-vl-cpu/' "$ENV_FILE"
                sed -i.bak 's/^VLM_PADDLEOCR_MODEL=.*/VLM_PADDLEOCR_MODEL=paddleocr-vl-cpu/' "$ENV_FILE" 2>/dev/null || echo "VLM_PADDLEOCR_MODEL=paddleocr-vl-cpu" >> "$ENV_FILE"
                sed -i.bak '/^PADDLEOCR_VERSION=/d' "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/paddle/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=cpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=cpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=runc/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=runc" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi

            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=paddleocr-vl-cpu"
            echo "   VLM_SERVICE_CONTEXT=./docker/paddle"
            echo "   PADDLEOCR_DEVICE=cpu"
            echo "   VLM_RUNTIME=runc (CPU mode)"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container (CPU mode)...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to PaddleOCR-VL (CPU mode) and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;

        marker)
            echo -e "${YELLOW}Switching to Marker (PDF to Markdown)${NC}"
            
            if [ -f "$ENV_FILE" ]; then
                # Update existing .env
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=marker/' "$ENV_FILE"
                sed -i.bak '/^PADDLEOCR_VERSION=/d' "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/marker/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=cpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=cpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=runc/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=runc" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi
            
            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=marker"
            echo "   VLM_SERVICE_CONTEXT=./docker/marker"
            echo "   PADDLEOCR_DEVICE=cpu"
            echo "   VLM_RUNTIME=runc (CPU mode)"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container (using cache)...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to Marker and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;

        mineru)
            echo -e "${PURPLE}Switching to MinerU (PDF to Markdown)${NC}"
            
            if [ -f "$ENV_FILE" ]; then
                # Update existing .env
                sed -i.bak 's/^VLM_MODEL=.*/VLM_MODEL=mineru/' "$ENV_FILE"
                sed -i.bak '/^PADDLEOCR_VERSION=/d' "$ENV_FILE"
                sed -i.bak 's/^VLM_SERVICE_CONTEXT=.*/VLM_SERVICE_CONTEXT=.\/docker\/mineru/' "$ENV_FILE"
                sed -i.bak 's/^PADDLEOCR_DEVICE=.*/PADDLEOCR_DEVICE=cpu/' "$ENV_FILE" 2>/dev/null || echo "PADDLEOCR_DEVICE=cpu" >> "$ENV_FILE"
                sed -i.bak 's/^VLM_RUNTIME=.*/VLM_RUNTIME=runc/' "$ENV_FILE" 2>/dev/null || echo "VLM_RUNTIME=runc" >> "$ENV_FILE"
                sed -i.bak 's/^NVIDIA_VISIBLE_DEVICES=.*/NVIDIA_VISIBLE_DEVICES=/' "$ENV_FILE" 2>/dev/null || echo "NVIDIA_VISIBLE_DEVICES=" >> "$ENV_FILE"
                rm -f "$ENV_FILE.bak"
            else
                echo -e "${RED}Error: .env file not found${NC}"
                echo "Please copy .env.example to .env first"
                exit 1
            fi
            
            echo ""
            echo "✅ Configuration updated"
            echo "   VLM_MODEL=mineru"
            echo "   VLM_SERVICE_CONTEXT=./docker/mineru"
            echo "   PADDLEOCR_DEVICE=cpu"
            echo "   VLM_RUNTIME=runc (CPU mode)"
            echo ""
            echo -e "${BLUE}Rebuilding VLM container (using cache)...${NC}"
            cd "$PROJECT_ROOT"
            docker-compose stop vlm
            docker-compose build vlm
            docker-compose up -d vlm
            echo ""
            echo -e "${GREEN}✅ Switched to MinerU and container restarted${NC}"
            echo "   Check health: curl http://localhost:8001/health"
            ;;
            
        *)
            echo -e "${RED}Error: Unknown model '$target_model'${NC}"
            show_usage
            exit 1
            ;;
    esac
}

# Main
case "${1:-}" in
    paddleocr-v6|paddleocr|paddleocr-vl|paddleocr-vl-cpu|marker|mineru)
        switch_model "$1"
        echo ""
        show_status
        ;;
    status)
        show_status
        ;;
    *)
        show_usage
        exit 1
        ;;
esac
