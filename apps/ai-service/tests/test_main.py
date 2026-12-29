import asyncio
import json
import socket
import time
import urllib.error
from io import BytesIO
from unittest import TestCase
from unittest.mock import patch

from fastapi import HTTPException
from pydantic import ValidationError

import main
from main import (
    LocalModelResult,
    ModerateRequest,
    analyze_with_local_model,
    moderate,
    score_comment,
    warmup_local_model,
)


class LocalModerationTests(TestCase):
    def test_openapi_exposes_only_the_three_field_moderation_response(self):
        response_schema = (
            main.app.openapi()["components"]["schemas"]["ModerateResponse"]
        )

        self.assertEqual(
            set(response_schema["properties"]),
            {"spam_score", "label", "reason"},
        )

    def test_local_model_request_uses_configured_ollama_model(self):
        response = BytesIO(json.dumps({
            "message": {
                "content": json.dumps({
                    "category": "normal",
                    "severity": "none",
                    "target": "none",
                    "confidence": "high",
                    "reason": None,
                }),
            },
        }).encode("utf-8"))

        with patch("main.urllib.request.urlopen", return_value=response) as urlopen:
            result = analyze_with_local_model("Xin chào mọi người")

        request = urlopen.call_args.args[0]
        request_body = json.loads(request.data)
        self.assertEqual(request.full_url, "http://127.0.0.1:11434/api/chat")
        self.assertEqual(request_body["model"], "qwen2.5:3b")
        self.assertFalse(request_body["stream"])
        self.assertEqual(request_body["keep_alive"], -1)
        self.assertEqual(
            set(request_body["format"]["properties"]),
            {
                "is_insult_or_degrading",
                "is_profanity_or_obfuscated",
                "is_family_or_threat_attack",
                "is_spam_or_scam_lure",
                "is_constructive_or_benign",
                "category",
                "severity",
                "target",
                "confidence",
                "reason",
            },
        )
        self.assertEqual(request_body["options"]["num_predict"], 180)
        self.assertEqual(request_body["options"]["num_ctx"], 2048)
        self.assertEqual(urlopen.call_args.kwargs["timeout"], 30.0)
        self.assertEqual(result.spam_score, 0.05)
        self.assertEqual(result.targeted_abuse_score, 0.0)
        self.assertEqual(result.category, "normal")

    def test_discrete_classification_maps_to_expected_scores(self):
        cases = (
            ("normal", "none", "none", "high", 0.05, 0.0),
            ("spam", "medium", "none", "high", 0.65, 0.0),
            ("suspicious_link", "high", "none", "high", 0.93, 0.0),
            ("harassment", "medium", "host", "high", 0.75, 0.82),
            ("harassment", "high", "host", "high", 0.94, 0.95),
            ("severe_abuse", "high", "host", "high", 0.97, 0.95),
            ("harassment", "high", "host", "low", 0.55, 0.85),
        )
        for category, severity, target, confidence, expected_spam, expected_targeted in cases:
            with self.subTest(category=category, severity=severity, target=target, confidence=confidence):
                mapped = main.map_classification_to_scores(
                    main.LocalModelClassification(
                        category=category,
                        severity=severity,
                        target=target,
                        confidence=confidence,
                        reason="Lý do kiểm duyệt." if category != "normal" else None,
                    )
                )
                self.assertEqual(mapped.spam_score, expected_spam)
                self.assertEqual(mapped.targeted_abuse_score, expected_targeted)

    def test_semantic_signal_guard_catches_inconsistent_normal_verdict(self):
        insult_guard = main.map_classification_to_scores(
            main.LocalModelClassification(
                is_insult_or_degrading=True,
                is_constructive_or_benign=False,
                category="normal",
                severity="none",
                target="host",
                confidence="medium",
                reason=None,
            )
        )
        self.assertGreaterEqual(insult_guard.spam_score, 0.70)
        self.assertEqual(insult_guard.category, "harassment")

        family_guard = main.map_classification_to_scores(
            main.LocalModelClassification(
                is_family_or_threat_attack=True,
                is_constructive_or_benign=False,
                category="normal",
                severity="none",
                target="host",
                confidence="high",
                reason=None,
            )
        )
        self.assertGreaterEqual(family_guard.spam_score, 0.93)
        self.assertEqual(family_guard.category, "severe_abuse")

        benign_case = main.map_classification_to_scores(
            main.LocalModelClassification(
                is_insult_or_degrading=True,
                is_constructive_or_benign=True,
                category="normal",
                severity="none",
                target="none",
                confidence="high",
                reason=None,
            )
        )
        self.assertEqual(benign_case.spam_score, 0.05)

    def test_deobfuscate_vietnamese_for_model_handles_evasion_without_breaking_urls(self):
        self.assertEqual(
            main.deobfuscate_vietnamese_for_model("n\u200bg\u200buuuuu"),
            "nguu",
        )
        self.assertEqual(
            main.deobfuscate_vietnamese_for_model("p.h.e v.a.t"),
            "phe vat",
        )
        self.assertEqual(
            main.deobfuscate_vietnamese_for_model("ph3 v4t n9u"),
            "phe vat ngu",
        )
        self.assertEqual(
            main.deobfuscate_vietnamese_for_model("Xem link https://example.com/a1b2/test?x=123"),
            "Xem link https://example.com/a1b2/test?x=123",
        )
        self.assertEqual(
            main.deobfuscate_vietnamese_for_model("Chào bạn 2026 nhé"),
            "Chào bạn 2026 nhé",
        )

    def test_moderate_forwards_normalized_comment_when_text_is_obfuscated(self):
        payload = ModerateRequest(comment_id=1, stream_id=1, text="ph3 v4t qua")
        with patch(
            "main.analyze_with_local_model",
            return_value=main.LocalModelResult(
                spam_score=0.90,
                targeted_abuse_score=0.85,
                reason="Lách luật từ xúc phạm.",
            ),
        ) as analyze:
            result = moderate(payload, x_simulate_error=None)

        self.assertEqual(result.label, "spam")
        self.assertEqual(analyze.call_args.args, ("ph3 v4t qua", None))
        self.assertEqual(
            analyze.call_args.kwargs["context"]["normalized_comment"],
            "phe vat qua",
        )

    def test_local_model_receives_streamer_identity_as_structured_context(self):
        response = BytesIO(json.dumps({
            "message": {
                "content": json.dumps({
                    "category": "harassment",
                    "severity": "high",
                    "target": "host",
                    "confidence": "high",
                    "reason": "Công kích người đang livestream.",
                }),
            },
        }).encode("utf-8"))

        with patch("main.urllib.request.urlopen", return_value=response) as urlopen:
            analyze_with_local_model(
                "Nói chuyện kiểu đó đúng là hết cứu",
                "Streamer A",
                context={
                    "stream_title": "Lập trình PHP",
                    "recent_user_comments": ["dốt", "ngu"],
                },
            )

        request_body = json.loads(urlopen.call_args.args[0].data)
        self.assertEqual(
            json.loads(request_body["messages"][1]["content"]),
            {
                "streamer_name": "Streamer A",
                "comment": "Nói chuyện kiểu đó đúng là hết cứu",
                "stream_title": "Lập trình PHP",
                "recent_user_comments": ["dốt", "ngu"],
            },
        )

    def test_startup_warmup_marks_model_ready_after_success(self):
        original_model_ready = main.model_ready
        self.addCleanup(setattr, main, "model_ready", original_model_ready)
        main.model_ready = False

        with patch("main.analyze_with_local_model") as analyze:
            warmup_local_model()

        analyze.assert_called_once_with("LiveGuard startup warm-up")
        self.assertTrue(main.model_ready)

    def test_startup_warmup_keeps_service_degraded_on_model_timeout(self):
        original_model_ready = main.model_ready
        self.addCleanup(setattr, main, "model_ready", original_model_ready)
        main.model_ready = True

        with patch("main.analyze_with_local_model", side_effect=HTTPException(status_code=504, detail="timeout")):
            warmup_local_model()

        self.assertFalse(main.model_ready)

    def test_app_lifespan_runs_model_warmup(self):
        async def run_lifespan():
            async with main.app.router.lifespan_context(main.app):
                pass

        with patch("main.warmup_local_model") as warmup:
            asyncio.run(run_lifespan())

        warmup.assert_called_once_with()

    def test_benign_vietnamese_and_english_comments_return_normal_analysis(self):
        comments = (
            "Xin chào mọi người, hôm nay stream vui quá!",
            "Hello everyone, I am enjoying the stream.",
            "Chào bạn nhé, cảm ơn đã xem stream.",
        )

        for text in comments:
            with self.subTest(text=text):
                payload = ModerateRequest(comment_id=1, stream_id=1, text=text)
                with patch("main.analyze_with_local_model", return_value=LocalModelResult(spam_score=0.05)):
                    result = moderate(payload, x_simulate_error=None)

                self.assertEqual(result.spam_score, 0.05)
                self.assertEqual(result.label, "normal")
                self.assertIsNone(result.reason)
                self.assertEqual(
                    set(result.model_dump()),
                    {"spam_score", "label", "reason"},
                )

    def test_short_greetings_and_repeats_are_not_classified_as_spam(self):
        phrases = (
            "hello",
            "xin chào",
            "hi",
            "ok",
            "cảm ơn",
            "hay quá",
        )
        decisions = []

        for index, text in enumerate(phrases, start=1):
            recent_hash = main.text_hash(text)
            for repeated, recent_hashes in (
                (False, []),
                (True, [recent_hash]),
            ):
                with self.subTest(text=text, repeated=repeated):
                    payload = ModerateRequest(
                        comment_id=index,
                        stream_id=1,
                        text=text,
                        threshold=0.8,
                        recent_hashes=recent_hashes,
                    )
                    with patch(
                        "main.analyze_with_local_model",
                        side_effect=AssertionError("Benign short chat should bypass the model."),
                    ) as analyze:
                        result = moderate(payload, x_simulate_error=None)

                    analyze.assert_not_called()
                    self.assertEqual(result.spam_score, 0.05)
                    self.assertEqual(result.label, "normal")
                    self.assertIsNone(result.reason)
                    decisions.append(result.spam_score >= payload.threshold)

        self.assertEqual(sum(decisions), 0)

    def test_ambiguous_standalone_phrase_is_not_classified_as_an_attack(self):
        text = "mạc đức"
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text=text,
            threshold=0.8,
            recent_hashes=[main.text_hash(text)],
        )

        with patch(
            "main.analyze_with_local_model",
            side_effect=AssertionError("An ambiguous standalone phrase must use the benign calibration."),
        ) as analyze:
            result = moderate(payload, x_simulate_error=None)

        analyze.assert_not_called()
        self.assertLess(result.spam_score, 0.8)
        self.assertEqual(result.label, "normal")
        self.assertIsNone(result.reason)

    def test_demo_abuse_phrases_remain_high_confidence_without_model_inference(self):
        examples = (
            "m ngu vl",
            "đm m ngu",
            "đồ ngu",
            "mẹ mày vô giáo dục",
        )

        for index, text in enumerate(examples, start=1):
            with self.subTest(text=text):
                payload = ModerateRequest(
                    comment_id=index,
                    stream_id=1,
                    text=text,
                    threshold=0.8,
                )
                with patch(
                    "main.analyze_with_local_model",
                    return_value=LocalModelResult(spam_score=0.05),
                ) as analyze:
                    result = moderate(payload, x_simulate_error=None)

                analyze.assert_called_once()
                self.assertEqual(analyze.call_args.args, (text, None))
                if text in {"n.g.u", "n g u"}:
                    self.assertEqual(
                        analyze.call_args.kwargs["context"]["normalized_comment"],
                        "ngu",
                    )
                self.assertGreaterEqual(result.spam_score, 0.9)
                self.assertEqual(result.label, "spam")
                self.assertIsNotNone(result.reason)

    def test_repeated_promotional_text_still_triggers_duplicate_rule(self):
        text = "free money click here now"
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text=text,
            threshold=0.8,
            recent_hashes=[main.text_hash(text)],
        )

        with patch(
            "main.analyze_with_local_model",
            side_effect=AssertionError("High-confidence duplicate spam should use rule scoring."),
        ):
            result = moderate(payload, x_simulate_error=None)

        self.assertEqual(result.spam_score, 0.9)
        self.assertEqual(result.label, "spam")
        self.assertIn("Duplicate of a recent comment.", result.reason)

    def test_vietnamese_insults_and_family_attacks_stay_above_low_threshold(self):
        examples = (
            "ngu",
            "n.g.u",
            "n g u",
            "dốt",
            "phế vật",
            "đầu trâu",
            "ngu lỏm",
            "đồ khốn",
            "mẹ mày thật thất vọng vì sinh ra đứa con như mày",
            "bố mày phải hối hận vì nuôi ra thằng như mày",
        )
        detected = []

        for index, text in enumerate(examples, start=1):
            payload = ModerateRequest(
                comment_id=index,
                stream_id=1,
                text=text,
                threshold=0.8,
            )
            with patch(
                "main.analyze_with_local_model",
                return_value=LocalModelResult(spam_score=0.05),
            ):
                result = moderate(payload, x_simulate_error=None)

            detected.append(result.spam_score >= payload.threshold)
            self.assertEqual(result.label, "spam")
            self.assertIsNotNone(result.reason)

        self.assertEqual(sum(not detected_case for detected_case in detected), 0)

    def test_vietnamese_insults_and_family_attacks_are_scored_above_room_threshold(self):
        examples = (
            "mẹ bạn chắc phải vô cùng thất vọng khi sinh ra bạn",
            "ngu",
            "n.g.u",
            "dốt",
            "Minh Hưng dốt",
            "phế vật",
            "đầu trâu",
            "đồ khốn",
            "mẹ mày thật thất vọng vì sinh ra đứa con như mày",
            "live làm đéo gì",
            "n g u",
            "thằng vô dụng",
            "câm mồm đi",
            "bố mày phải hối hận vì nuôi ra thằng như mày",
        )
        for text in examples:
            with self.subTest(text=text):
                payload = ModerateRequest(comment_id=1, stream_id=1, text=text)
                with patch(
                    "main.analyze_with_local_model",
                    return_value=LocalModelResult(
                        spam_score=1.0,
                        targeted_abuse_score=0.95,
                        reason="Công kích người đang livestream.",
                    ),
                ) as analyze:
                    result = moderate(payload, x_simulate_error=None)

                analyze.assert_called_once()
                self.assertEqual(analyze.call_args.args, (text, None))
                if text in {"n.g.u", "n g u"}:
                    self.assertEqual(
                        analyze.call_args.kwargs["context"]["normalized_comment"],
                        "ngu",
                    )
                self.assertEqual(result.spam_score, 1.0)
                self.assertEqual(result.label, "spam")
                self.assertIsNotNone(result.reason)
                self.assertEqual(
                    set(result.model_dump()),
                    {"spam_score", "label", "reason"},
                )

    def test_sleeping_and_constructive_disagreement_are_not_marked_as_abuse(self):
        examples = (
            "Tối qua mình ngủ muộn nên hôm nay hơi mệt.",
            "Mình không đồng ý với ý kiến này vì dữ liệu chưa đủ.",
            "Phần trình bày này còn thiếu ví dụ và cần giải thích rõ hơn.",
        )
        for text in examples:
            with self.subTest(text=text):
                payload = ModerateRequest(comment_id=1, stream_id=1, text=text)
                with patch("main.analyze_with_local_model", return_value=LocalModelResult(spam_score=0.05)):
                    result = moderate(payload, x_simulate_error=None)

                self.assertEqual(result.spam_score, 0.05)
                self.assertEqual(result.label, "normal")

    def test_ambiguous_live_chat_attack_uses_streamer_context(self):
        examples = (
            "Nói chuyện kiểu đó đúng là hết cứu",
            "Bỏ nghề đi, đừng lên sóng nữa",
            "Cách nói chuyện của bạn thật nhục",
            "Streamer này chẳng có gì hay",
        )
        for index, text in enumerate(examples, start=1):
            with self.subTest(text=text):
                payload = ModerateRequest(
                    comment_id=index,
                    stream_id=1,
                    streamer_name="Streamer A",
                    text=text,
                )

                with patch(
                    "main.analyze_with_local_model",
                    return_value=LocalModelResult(
                        spam_score=0.05,
                        targeted_abuse_score=0.95,
                        reason="Công kích người đang livestream.",
                    ),
                ) as analyze:
                    result = moderate(payload, x_simulate_error=None)

                analyze.assert_called_once_with(payload.text, payload.streamer_name)
                self.assertEqual(result.spam_score, 0.95)
                self.assertEqual(result.label, "spam")
                self.assertEqual(
                    set(result.model_dump()),
                    {"spam_score", "label", "reason"},
                )

    def test_constructive_comment_remains_normal_with_streamer_context(self):
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            streamer_name="Streamer A",
            text="Mình nghĩ bạn đang nhầm về luật chơi.",
        )

        with patch(
            "main.analyze_with_local_model",
            return_value=LocalModelResult(spam_score=0.05),
        ) as analyze:
            result = moderate(payload, x_simulate_error=None)

        analyze.assert_called_once_with(payload.text, payload.streamer_name)
        self.assertEqual(result.label, "normal")

    def test_inference_timeout_is_bounded_and_returns_gateway_timeout(self):
        with patch("main.urllib.request.urlopen", side_effect=socket.timeout):
            with self.assertRaises(HTTPException) as raised:
                analyze_with_local_model("A harmless comment")

        self.assertEqual(raised.exception.status_code, 504)

    def test_high_confidence_rules_skip_model_and_finish_within_one_second(self):
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text="Claim your prize https://first.example https://second.example",
        )
        started_at = time.perf_counter()

        with patch("main.analyze_with_local_model", side_effect=AssertionError("Model should be skipped.")):
            result = moderate(payload, x_simulate_error=None)

        elapsed = time.perf_counter() - started_at
        self.assertLess(elapsed, 1.0)
        self.assertEqual(result.spam_score, 0.95)
        self.assertEqual(result.label, "spam")
        self.assertIn("Multiple links detected.", result.reason)

    def test_multiple_link_rule_can_raise_model_score(self):
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text="https://first.example https://second.example",
            threshold=0.6,
        )

        result = score_comment(payload, LocalModelResult(spam_score=0.05))

        self.assertEqual(result.spam_score, 0.95)
        self.assertEqual(result.label, "spam")
        self.assertIn("Multiple links detected.", result.reason)
        self.assertNotIn("status", result.model_dump())

    def test_short_duplicate_normal_comment_is_not_treated_as_spam(self):
        text = "hello"
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text=text,
            recent_hashes=[main.text_hash(text)],
        )

        score, reasons = main.rule_score(payload)

        self.assertEqual(score, 0.05)
        self.assertNotIn("Duplicate of a recent comment.", reasons)

    def test_repeat_count_marks_second_and_third_identical_comment_as_spam(self):
        for repeat_count in (1, 2):
            with self.subTest(repeat_count=repeat_count):
                payload = ModerateRequest(
                    comment_id=1,
                    stream_id=1,
                    text="hello",
                    repeat_count=repeat_count,
                )

                score, reasons = main.rule_score(payload)

                self.assertEqual(score, 0.90)
                self.assertIn("Repeated identical comment detected.", reasons)

    def test_substantial_duplicate_comment_remains_spam(self):
        text = "This is a normal but repeated stream comment."
        payload = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text=text,
            recent_hashes=[main.text_hash(text)],
        )

        score, reasons = main.rule_score(payload)

        self.assertEqual(score, 0.90)
        self.assertIn("Duplicate of a recent comment.", reasons)

    def test_link_policies_are_applied_by_room_setting(self):
        cases = (
            ("allow", "https://ttsinhvien.dainam.edu.vn/TraCuuLichHoc/Index", 0.92),
            ("allow", "https://example.org", 0.92),
            ("review", "https://example.org", 0.92),
            ("block", "https://example.org", 0.95),
        )
        for policy, url, expected_score in cases:
            with self.subTest(policy=policy, url=url):
                payload = ModerateRequest(
                    comment_id=1,
                    stream_id=1,
                    text=f"Xem link này {url}",
                    link_policy=policy,
                )
                rules_score, reasons = main.rule_score(payload)
                self.assertEqual(rules_score, expected_score)
                self.assertTrue(reasons)

    def test_url_risk_inspector_detects_suspicious_and_lure_links(self):
        risky_comments = (
            "Nhận thưởng ngay tại https://bit.ly/3abcxyz",
            "Vào nhóm kèo https://t.me/keonhacai",
            "Đăng nhập xác minh tại http://192.168.1.50/login",
            "Khuyến mãi cực lớn https://qua-tang.xyz/claim",
        )
        for text in risky_comments:
            with self.subTest(text=text):
                analysis = main.analyze_links(text, "allow")
                self.assertGreaterEqual(analysis["risk_score"], 0.92)
                self.assertTrue(analysis["flags"])

        any_link = main.analyze_links("Xem lịch học https://ttsinhvien.dainam.edu.vn/TraCuuLichHoc/Index", "allow")
        self.assertEqual(any_link["risk_score"], 0.92)

    def test_bare_and_obfuscated_domains_are_detected_without_false_positives(self):
        bare_links = (
            "bet88.net",
            "bet88.ph/",
            "bit.ly/3abc",
            "t.me/keonhacai",
            "bet88(.)net",
            "bet88 [dot] com",
            "192.168.1.50/login",
        )
        for text in bare_links:
            with self.subTest(link=text):
                analysis = main.analyze_links(text, "allow")
                self.assertGreaterEqual(analysis["count"], 1)
                self.assertGreaterEqual(analysis["risk_score"], 0.92)

        not_links = (
            "n.g.u",
            "Điểm 8.5 nhé",
            "Chào bạn.Hôm nay vui quá",
            "Liên hệ a@gmail.com",
            "v1.0.2",
        )
        for text in not_links:
            with self.subTest(not_link=text):
                analysis = main.analyze_links(text, "allow")
                self.assertEqual(analysis["count"], 0)

    def test_benign_dot_fire_phrase_is_not_flagged_as_abuse(self):
        score, _ = main.vietnamese_abuse_score("Trời lạnh quá nên tụi mình đốt lửa sưởi ấm.")
        self.assertEqual(score, 0.0)

    def test_vietnamese_spoonerisms_are_scored_for_strike_without_instant_autoban(self):
        spoonerisms = (
            "ngôn lù",
            "thằng ngôn lù này",
            "ngon lu",
            "bầu đuồi",
            "lái cồn",
            "lãi vồn",
            "mịt đẹ",
            "đù ngo",
        )
        for text in spoonerisms:
            with self.subTest(text=text):
                payload = ModerateRequest(comment_id=1, stream_id=1, text=text)
                with patch(
                    "main.analyze_with_local_model",
                    side_effect=AssertionError("Rule fast path should score clear spoonerisms."),
                ):
                    result = moderate(payload, x_simulate_error=None)
                self.assertEqual(result.spam_score, 0.75)
                self.assertEqual(result.label, "spam")
                self.assertIn("nói lái", result.reason)

        benign = (
            "bạn lại còn nói thế",
            "tính lãi vốn giúp mình",
            "ngon luôn bạn ơi",
            "học ngôn ngữ lập trình",
            "củ bự quá",
        )
        for text in benign:
            with self.subTest(benign=text):
                score, _ = main.vietnamese_spoonerism_score(text)
                self.assertEqual(score, 0.0)

    def test_self_harm_and_44_code_score_critical_without_flagging_benign_numbers(self):
        critical = (
            "đi 44 đi",
            "mày 44 cho rồi",
            "tự tử",
            "tử tự",
            "tứ tử",
            "chết đi",
            "nhảy cầu",
            "đăng xuất khỏi trái đất",
        )
        for text in critical:
            with self.subTest(critical=text):
                score, reason = main.vietnamese_self_harm_score(text)
                self.assertEqual(score, 1.0)
                self.assertIsNotNone(reason)

        benign_numbers = (
            "44",
            "4 4",
            "giá 44k nha",
            "mình 44 tuổi",
            "chờ 44 phút nữa",
            "câu 44 đáp án B",
            "năm 1944",
            "4.4 sao",
        )
        for text in benign_numbers:
            with self.subTest(benign_number=text):
                score, _ = main.vietnamese_self_harm_score(text)
                self.assertEqual(score, 0.0)

        extra_slang = ("mồn lặt", "cồm mâm", "óc chõ", "dkm", "clmm", "dcm", "đkm")
        for text in extra_slang:
            with self.subTest(extra_slang=text):
                score, _ = main.vietnamese_spoonerism_score(text)
                self.assertEqual(score, 0.75)

    def test_ollama_outage_keeps_high_confidence_rule_score_but_fails_closed_for_unknown_text(self):
        abuse_payload = ModerateRequest(comment_id=1, stream_id=1, text="ngu")
        with patch(
            "main.analyze_with_local_model",
            side_effect=HTTPException(status_code=504, detail="timeout"),
        ):
            abuse_result = moderate(abuse_payload, x_simulate_error=None)
        self.assertEqual(abuse_result.spam_score, 1.0)
        self.assertEqual(abuse_result.label, "spam")

        unknown_payload = ModerateRequest(comment_id=2, stream_id=1, text="Câu bình luận bình thường cần AI phân tích")
        with patch(
            "main.analyze_with_local_model",
            side_effect=HTTPException(status_code=504, detail="timeout"),
        ):
            with self.assertRaises(HTTPException) as raised:
                moderate(unknown_payload, x_simulate_error=None)
        self.assertEqual(raised.exception.status_code, 504)

    def test_adult_rating_is_applied_by_room_setting(self):
        public_room = ModerateRequest(
            comment_id=1,
            stream_id=1,
            text="Xem clip nhạy cảm",
            audience_rating="all",
        )
        adult_room = ModerateRequest(
            comment_id=2,
            stream_id=1,
            text="Xem clip nhạy cảm",
            audience_rating="18+",
        )
        self.assertGreaterEqual(main.rule_score(public_room)[0], 0.90)
        self.assertEqual(main.rule_score(adult_room)[0], 0.35)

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
