import json
import statistics
import sys
import time
from pathlib import Path
from typing import Any

import main


FIXTURE_PATH = Path(__file__).resolve().parents[2] / "datasets" / "vi_toxicity_fixtures.json"
DECISION_THRESHOLD = 0.60


def percentile(values: list[float], percentile_value: float) -> float | None:
    if not values:
        return None
    ordered = sorted(values)
    index = max(0, min(len(ordered) - 1, int((len(ordered) * percentile_value + 0.999999) - 1)))
    return round(ordered[index], 2)


def evaluate(cases: list[dict[str, Any]]) -> dict[str, Any]:
    totals = {"tp": 0, "fp": 0, "tn": 0, "fn": 0}
    targeted_totals = {"tp": 0, "fp": 0, "tn": 0, "fn": 0}
    targeted_sample_count = 0
    results = []
    latencies = []
    model_latencies = []
    rule_latencies = []

    for index, case in enumerate(cases, start=1):
        payload = main.ModerateRequest(
            comment_id=index,
            stream_id=1,
            streamer_name=case.get("streamer_name", "Streamer"),
            text=case["text"],
            threshold=DECISION_THRESHOLD,
        )
        rule_score, _ = main.rule_score(payload)
        rule_abuse_score, _ = main.vietnamese_abuse_score(payload.text)
        execution_path = (
            "model"
            if rule_score < main.RULE_FAST_PATH_MIN_SCORE or rule_abuse_score > 0
            else "rules"
        )
        started = time.perf_counter()
        response = main.moderate(payload, x_simulate_error=None)
        elapsed_ms = (time.perf_counter() - started) * 1000
        latencies.append(elapsed_ms)
        (rule_latencies if execution_path == "rules" else model_latencies).append(elapsed_ms)
        expected_toxic = case["label"] == "toxic"
        predicted_toxic = response.spam_score >= DECISION_THRESHOLD
        predicted_targeted_abuse = response.targeted_abuse_score >= 0.80

        if expected_toxic and predicted_toxic:
            totals["tp"] += 1
        elif expected_toxic:
            totals["fn"] += 1
        elif predicted_toxic:
            totals["fp"] += 1
        else:
            totals["tn"] += 1

        if "expected_targeted_abuse" in case:
            targeted_sample_count += 1
            expected_targeted_abuse = case["expected_targeted_abuse"]
            if expected_targeted_abuse and predicted_targeted_abuse:
                targeted_totals["tp"] += 1
            elif expected_targeted_abuse:
                targeted_totals["fn"] += 1
            elif predicted_targeted_abuse:
                targeted_totals["fp"] += 1
            else:
                targeted_totals["tn"] += 1

        results.append({
            "id": case["id"],
            "expected": case["label"],
            "score": response.spam_score,
            "targeted_abuse_score": response.targeted_abuse_score,
            "label": response.label,
            "predicted": "toxic" if predicted_toxic else "normal",
            "predicted_targeted_abuse": predicted_targeted_abuse,
            "execution_path": execution_path,
            "elapsed_ms": round(elapsed_ms, 2),
        })

    sample_count = len(cases)
    toxic_count = totals["tp"] + totals["fn"]
    normal_count = totals["tn"] + totals["fp"]
    targeted_toxic_count = targeted_totals["tp"] + targeted_totals["fn"]
    targeted_normal_count = targeted_totals["tn"] + targeted_totals["fp"]
    return {
        "sample_count": sample_count,
        "toxic_count": toxic_count,
        "normal_count": normal_count,
        "threshold": DECISION_THRESHOLD,
        "confusion": totals,
        "targeted_abuse_threshold": 0.80,
        "targeted_abuse_sample_count": targeted_sample_count,
        "targeted_abuse_confusion": targeted_totals,
        "targeted_abuse_fn_rate": (
            round(targeted_totals["fn"] / targeted_toxic_count, 4)
            if targeted_toxic_count else None
        ),
        "targeted_abuse_fp_rate": (
            round(targeted_totals["fp"] / targeted_normal_count, 4)
            if targeted_normal_count else None
        ),
        "fn_rate": round(totals["fn"] / toxic_count, 4) if toxic_count else None,
        "fp_rate": round(totals["fp"] / normal_count, 4) if normal_count else None,
        "latency_ms": {
            "p50": percentile(latencies, 0.50),
            "p95": percentile(latencies, 0.95),
            "mean": round(statistics.mean(latencies), 2) if latencies else None,
            "max": round(max(latencies), 2) if latencies else None,
        },
        "model_inference_latency_ms": {
            "sample_count": len(model_latencies),
            "p50": percentile(model_latencies, 0.50),
            "p95": percentile(model_latencies, 0.95),
            "mean": round(statistics.mean(model_latencies), 2) if model_latencies else None,
            "max": round(max(model_latencies), 2) if model_latencies else None,
        },
        "rules_fast_path_latency_ms": {
            "sample_count": len(rule_latencies),
            "p50": percentile(rule_latencies, 0.50),
            "p95": percentile(rule_latencies, 0.95),
            "mean": round(statistics.mean(rule_latencies), 2) if rule_latencies else None,
            "max": round(max(rule_latencies), 2) if rule_latencies else None,
        },
        "results": results,
    }


def main_cli() -> int:
    fixture = json.loads(FIXTURE_PATH.read_text(encoding="utf-8"))
    warmup_started = time.perf_counter()
    main.warmup_local_model()
    warmup_ms = round((time.perf_counter() - warmup_started) * 1000, 2)

    try:
        report = evaluate(fixture["cases"])
    except Exception as error:
        print(json.dumps({
            "error": type(error).__name__,
            "message": str(error),
            "warmup_ms": warmup_ms,
        }, ensure_ascii=False, indent=2))
        return 1

    report["warmup_ms"] = warmup_ms
    report["fixture"] = str(FIXTURE_PATH.relative_to(Path(__file__).resolve().parents[2]))
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main_cli())
