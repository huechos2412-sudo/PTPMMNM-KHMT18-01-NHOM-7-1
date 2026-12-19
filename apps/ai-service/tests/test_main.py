import json
import urllib.error
from io import BytesIO
from unittest import TestCase
from unittest.mock import patch

from fastapi import HTTPException
from pydantic import ValidationError

from main import (
    LocalModelResult,
    ModerateRequest,
    analyze_with_local_model,
    score_comment,
)


class LocalModerationTests(TestCase):
    def test_local_model_request_uses_configured_ollama_model(self):
        response = BytesIO(json.dumps({
            "message": {
                "content": json.dumps({"spam_score": 0.12, "reason": None}),
            },
        }).encode("utf-8"))

        with patch("main.urllib.request.urlopen", return_value=response) as urlopen:
            result = analyze_with_local_model("Xin chào mọi người")

        request = urlopen.call_args.args[0]
        request_body = json.loads(request.data)
        self.assertEqual(request.full_url, "http://127.0.0.1:11434/api/chat")
        self.assertEqual(request_body["model"], "qwen2.5:3b")
        self.assertFalse(request_body["stream"])
        self.assertEqual(result.spam_score, 0.12)

    def test_multiple_link_rule_can_raise_model_score(self):
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text="https://first.example https://second.example",
            threshold=0.6,
        )

        result = score_comment(payload, LocalModelResult(spam_score=0.05))

        self.assertEqual(result.spam_score, 0.75)
        self.assertEqual(result.label, "spam")
        self.assertEqual(result.reason, "Multiple links detected.")
        self.assertNotIn("status", result.model_dump())

    def test_analysis_label_is_independent_of_room_threshold(self):
        labels = []
        for threshold in (0.2, 0.8):
            payload = ModerateRequest(
                comment_id=1,
                stream_id=1,
                text="A mildly promotional comment",
                threshold=threshold,
            )
            labels.append(score_comment(
                payload,
                LocalModelResult(spam_score=0.45, reason="Mild promotion."),
            ).label)

        self.assertEqual(labels, ["review", "review"])

    def test_rejects_empty_and_whitespace_only_text(self):
        for text in ("", " \t\r\n "):
            with self.subTest(text=repr(text)):
                with self.assertRaises(ValidationError):
                    ModerateRequest(comment_id=1, stream_id=1, text=text)

    def test_rejects_thresholds_outside_zero_to_one(self):
        for threshold in (-0.01, 1.01):
            with self.subTest(threshold=threshold):
                with self.assertRaises(ValidationError):
                    ModerateRequest(
                        comment_id=1,
                        stream_id=1,
                        text="A comment",
                        threshold=threshold,
                    )

    def test_rejects_non_positive_database_ids(self):
        with self.assertRaises(ValidationError):
            ModerateRequest(comment_id=0, stream_id=1, text="A comment")
        with self.assertRaises(ValidationError):
            ModerateRequest(comment_id=1, stream_id=-1, text="A comment")
        with self.assertRaises(ValidationError):
            ModerateRequest(
                comment_id=1,
                stream_id=1,
                author_id=0,
                text="A comment",
            )

    def test_accepts_threshold_endpoints_and_external_author(self):
        for threshold in (0.0, 1.0):
            payload = ModerateRequest(
                comment_id=1,
                stream_id=1,
                author_id=None,
                text="A comment",
                threshold=threshold,
            )
            self.assertIsNone(payload.author_id)

    def test_label_boundaries_are_explicit(self):
        cases = (
            (0.299, "normal"),
            (0.3, "review"),
            (0.599, "review"),
            (0.6, "spam"),
        )
        for score, expected_label in cases:
            with self.subTest(score=score):
                payload = ModerateRequest(
                    comment_id=1,
                    stream_id=1,
                    text="A comment",
                )
                result = score_comment(payload, LocalModelResult(spam_score=score))
                self.assertEqual(result.label, expected_label)

    def test_unavailable_ollama_fails_closed_with_service_error(self):
        with patch(
            "main.urllib.request.urlopen",
            side_effect=urllib.error.URLError("connection refused"),
        ):
            with self.assertRaises(HTTPException) as raised:
                analyze_with_local_model("A harmless comment")

        self.assertEqual(raised.exception.status_code, 503)
