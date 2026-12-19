import argparse
import json
import math
import statistics
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any, Optional, Union


ROOT = Path(__file__).resolve().parents[3]
DEFAULT_FIXTURE = ROOT / "datasets" / "p4_moderation_fixtures.json"
DEFAULT_TEXT = "Chào mọi người, buổi livestream hôm nay rất hay!"


def percentile(values: list[float], quantile: float) -> float:
    ordered = sorted(values)
    rank = max(1, math.ceil(quantile * len(ordered)))
    return ordered[rank - 1]


def moderate(
    url: str,
    payload: dict[str, Any],
    timeout: float,
) -> tuple[Union[int, str], Optional[dict[str, Any]], float]:
    request = urllib.request.Request(
        url,
        data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    started_at = time.perf_counter()
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            body = json.load(response)
            if not isinstance(body, dict):
                return "invalid_json_shape", None, time.perf_counter() - started_at
            return response.status, body, time.perf_counter() - started_at
    except urllib.error.HTTPError as error:
        error.read()
        return error.code, None, time.perf_counter() - started_at
    except (TimeoutError, urllib.error.URLError, json.JSONDecodeError, OSError) as error:
        return type(error).__name__, None, time.perf_counter() - started_at


def run_latency(url: str, runs: int, timeout: float) -> None:
    values = []
    for index in range(runs):
        status, _, elapsed = moderate(
            url,
            {
                "comment_id": index + 1,
                "stream_id": 1,
                "author_id": None,
                "text": DEFAULT_TEXT,
                "threshold": 0.6,
                "recent_hashes": [],
            },
            timeout,
        )
        print(f"sample={index + 1} status={status} elapsed_s={elapsed:.3f}")
        if status == 200:
            values.append(elapsed)

    if not values:
        print("No successful moderation samples; latency percentiles unavailable.")
        return

    print(
        "successful_samples=%d p50_s=%.3f p95_s=%.3f p99_s=%.3f min_s=%.3f max_s=%.3f"
        % (
            len(values),
            statistics.median(values),
            percentile(values, 0.95),
            percentile(values, 0.99),
            min(values),
            max(values),
        )
    )
    if len(values) > 1:
        warm_values = values[1:]
        print(
            "after_first_successful_sample=%d p50_s=%.3f p95_s=%.3f p99_s=%.3f"
            % (
                len(warm_values),
                statistics.median(warm_values),
                percentile(warm_values, 0.95),
                percentile(warm_values, 0.99),
            )
        )


def run_fixtures(url: str, fixture_path: Path, threshold: float, timeout: float) -> None:
    fixtures = json.loads(fixture_path.read_text(encoding="utf-8"))["cases"]
    counts = {
        label: sum(case["expected_label"] == label for case in fixtures)
        for label in ("normal", "spam", "review")
    }
    results = []

    for index, case in enumerate(fixtures):
        status, body, elapsed = moderate(
            url,
            {
                "comment_id": index + 1,
                "stream_id": 1,
                "author_id": None,
                "text": case["text"],
                "threshold": threshold,
                "recent_hashes": [],
            },
            timeout,
        )
        result = {
            "id": case["id"],
            "expected": case["expected_label"],
            "status": status,
            "score": body.get("spam_score") if body else None,
            "label": body.get("label") if body else None,
            "elapsed": elapsed,
        }
        results.append(result)
        print(
            "case=%s expected=%s status=%s score=%s label=%s elapsed_s=%.3f"
            % (
                result["id"],
                result["expected"],
                result["status"],
                result["score"],
                result["label"],
                result["elapsed"],
            )
        )

    normal = [result for result in results if result["expected"] == "normal"]
    spam = [result for result in results if result["expected"] == "spam"]
    classified_normal = [result for result in normal if result["status"] == 200]
    classified_spam = [result for result in spam if result["status"] == 200]
    review_count = counts["review"]
    false_positives = sum(
        result["score"] is not None and result["score"] >= threshold
        for result in classified_normal
    )
    false_negatives = sum(
        result["score"] is not None and result["score"] < threshold
        for result in classified_spam
    )
    abstentions = sum(result["status"] != 200 for result in results)
    print(
        "fixtures=%d expected_normal=%d expected_spam=%d expected_review=%d "
        "threshold=%.2f false_positives=%d/%d false_negatives=%d/%d abstentions=%d "
        "non_ascii_texts=%d"
        % (
            len(fixtures),
            counts["normal"],
            counts["spam"],
            review_count,
            threshold,
            false_positives,
            len(classified_normal),
            false_negatives,
            len(classified_spam),
            abstentions,
            sum(any(ord(character) > 127 for character in case["text"]) for case in fixtures),
        )
    )
    print("Review-labeled cases are excluded from binary FP/FN counts.")


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Measure local FastAPI moderation latency and labeled fixture outcomes."
    )
    parser.add_argument("--url", default="http://127.0.0.1:8001/v1/moderate")
    parser.add_argument("--mode", choices=("latency", "fixtures", "all"), default="all")
    parser.add_argument("--runs", type=int, default=20)
    parser.add_argument("--threshold", type=float, default=0.6)
    parser.add_argument("--timeout", type=float, default=10.0)
    parser.add_argument("--fixture", type=Path, default=DEFAULT_FIXTURE)
    args = parser.parse_args()

    if args.runs < 1:
        parser.error("--runs must be at least 1")
    if not 0 <= args.threshold <= 1:
        parser.error("--threshold must be between 0 and 1")
    if args.timeout <= 0:
        parser.error("--timeout must be positive")

    if args.mode in ("latency", "all"):
        print("Latency samples use a normal Vietnamese comment; the first request may be cold.")
        run_latency(args.url, args.runs, args.timeout)
    if args.mode in ("fixtures", "all"):
        run_fixtures(args.url, args.fixture, args.threshold, args.timeout)


if __name__ == "__main__":
    main()
