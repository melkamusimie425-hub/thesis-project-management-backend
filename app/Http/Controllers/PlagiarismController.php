<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\ProjectTitle;
use App\Models\Thesis;
use Illuminate\Http\Request;

/**
 * PlagiarismController
 *
 * Two independent analyses on a submitted text:
 *
 * 1. SIMILARITY CHECK
 *    Fuzzy-compares input against all approved project titles, thesis titles+abstracts,
 *    and proposal titles+abstracts stored in the database.
 *    Uses PHP's similar_text() — no external API needed.
 *
 * 2. AI-AUTHORSHIP DETECTION
 *    Pure statistical heuristics — no external API, runs fully offline:
 *    - Sentence-length burstiness  (human writing varies more than AI)
 *    - Vocabulary richness / type-token ratio (AI reuses tokens less)
 *    - Filler-phrase frequency  (AI overuses known transitional phrases)
 *    - Punctuation density      (AI tends toward cleaner, lower-punctuation prose)
 *    - Average word length      (AI slightly favours longer words)
 *    - Sentence uniformity      (AI sentence lengths cluster tightly)
 *    Each signal is weighted and combined into a 0-100 "AI probability" score.
 *    The method is a heuristic estimator — it is indicative, not conclusive.
 */
class PlagiarismController extends Controller
{
    /** Minimum similarity % to surface a plagiarism match. */
    private const THRESHOLD = 30;

    // ─────────────────────────────────────────────────────────────────────────
    // PUBLIC ENDPOINTS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST /api/plagiarism/check
     * Run both similarity check AND AI detection in one request.
     */
    public function check(Request $request)
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'min:5', 'max:5000'],
        ]);

        $input = trim($data['text']);

        return response()->json([
            'similarity' => $this->runSimilarityCheck($input),
            'ai'         => $this->runAiDetection($input),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SIMILARITY CHECK
    // ─────────────────────────────────────────────────────────────────────────

    private function runSimilarityCheck(string $input): array
    {
        $matches = [];

        // 1. Approved project titles
        $titles = ProjectTitle::with([
            'group:id,group_name,academic_year_id',
            'group.academicYear:id,year,semester',
        ])->where('status', 'approved')->get();

        foreach ($titles as $t) {
            $score = $this->similarity($input, $t->title);
            if ($score >= self::THRESHOLD) {
                $matches[] = [
                    'type'          => 'Project Title',
                    'title'         => $t->title,
                    'abstract'      => null,
                    'source'        => $t->group?->group_name ?? 'Industrial Project',
                    'academic_year' => $t->group?->academicYear
                                        ? $t->group->academicYear->year.' ('.$t->group->academicYear->semester.')'
                                        : null,
                    'similarity'    => round($score, 1),
                    'matched_field' => 'title',
                ];
            }
        }

        // 2. Theses
        $theses = Thesis::with([
            'student:id,first_name,middle_name,last_name',
            'academicYear:id,year,semester',
        ])->get();

        foreach ($theses as $th) {
            $ts = $this->similarity($input, $th->title);
            $as = $th->abstract ? $this->similarity($input, $th->abstract) : 0;
            $best = max($ts, $as);
            if ($best >= self::THRESHOLD) {
                $matches[] = [
                    'type'          => 'Thesis',
                    'title'         => $th->title,
                    'abstract'      => $th->abstract,
                    'source'        => $th->student
                                        ? trim($th->student->first_name.' '.($th->student->middle_name ?? '').' '.$th->student->last_name)
                                        : 'Graduate Student',
                    'academic_year' => $th->academicYear
                                        ? $th->academicYear->year.' ('.$th->academicYear->semester.')'
                                        : null,
                    'similarity'    => round($best, 1),
                    'matched_field' => $ts >= $as ? 'title' : 'abstract',
                ];
            }
        }

        // 3. Proposals
        $proposals = Proposal::with([
            'student:id,first_name,middle_name,last_name',
            'academicYear:id,year,semester',
        ])->get();

        foreach ($proposals as $pr) {
            $ts = $this->similarity($input, $pr->title);
            $as = $pr->abstract ? $this->similarity($input, $pr->abstract) : 0;
            $best = max($ts, $as);
            if ($best >= self::THRESHOLD) {
                $matches[] = [
                    'type'          => 'Thesis Proposal',
                    'title'         => $pr->title,
                    'abstract'      => $pr->abstract,
                    'source'        => $pr->student
                                        ? trim($pr->student->first_name.' '.($pr->student->middle_name ?? '').' '.$pr->student->last_name)
                                        : 'Graduate Student',
                    'academic_year' => $pr->academicYear
                                        ? $pr->academicYear->year.' ('.$pr->academicYear->semester.')'
                                        : null,
                    'similarity'    => round($best, 1),
                    'matched_field' => $ts >= $as ? 'title' : 'abstract',
                ];
            }
        }

        usort($matches, fn ($a, $b) => $b['similarity'] <=> $a['similarity']);

        $maxSim = count($matches) ? $matches[0]['similarity'] : 0;
        $risk   = match (true) {
            $maxSim >= 80 => 'high',
            $maxSim >= 55 => 'medium',
            $maxSim >= self::THRESHOLD => 'low',
            default => 'none',
        };

        return [
            'matches'   => $matches,
            'count'     => count($matches),
            'max_score' => $maxSim,
            'risk'      => $risk,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AI-AUTHORSHIP DETECTION
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Statistical heuristic signals and their weights.
     *
     * Each signal returns a value in [0, 1] where 1 = very likely AI.
     * Weights sum to 1.0.
     */
    private const SIGNALS = [
        'sentence_uniformity'   => 0.28,   // AI sentences cluster in length
        'filler_phrase_density' => 0.24,   // AI overuses known transitional boilerplate
        'low_burstiness'        => 0.20,   // human writing has more length variation
        'low_punctuation'       => 0.14,   // AI uses fewer commas, dashes, semicolons
        'high_avg_word_length'  => 0.08,   // AI slightly favours longer words
        'low_type_token_ratio'  => 0.06,   // AI reuses vocabulary less than humans
    ];

    /**
     * Common AI-generated filler phrases (case-insensitive).
     * Drawn from known GPT / Claude / Gemini writing patterns.
     */
    private const FILLER_PHRASES = [
        'it is worth noting', 'it is important to note', 'it should be noted',
        'in conclusion', 'in summary', 'to summarize', 'to conclude',
        'furthermore', 'moreover', 'additionally', 'in addition',
        'it is crucial', 'it is essential', 'it is vital',
        'plays a crucial role', 'plays an important role', 'plays a vital role',
        'in today\'s world', 'in the modern world', 'in today\'s society',
        'this paper aims', 'this study aims', 'this research aims',
        'as mentioned above', 'as stated above', 'as discussed above',
        'needless to say', 'without a doubt', 'it goes without saying',
        'delve into', 'shed light on', 'leverage', 'utilize',
        'robust', 'comprehensive', 'holistic approach', 'cutting-edge',
        'state-of-the-art', 'in-depth analysis', 'multifaceted',
        'at the end of the day', 'moving forward', 'going forward',
    ];

    private function runAiDetection(string $input): array
    {
        $text = trim($input);

        if (strlen($text) < 80) {
            return [
                'score'       => null,
                'verdict'     => 'insufficient',
                'label'       => 'Text Too Short',
                'description' => 'At least ~80 characters are needed for a reliable AI detection analysis.',
                'signals'     => [],
            ];
        }

        $sentences    = $this->tokenizeSentences($text);
        $words        = $this->tokenizeWords($text);
        $sentLengths  = array_map('strlen', $sentences);

        $signals = [
            'sentence_uniformity'   => $this->signalSentenceUniformity($sentLengths),
            'filler_phrase_density' => $this->signalFillerDensity($text, $words),
            'low_burstiness'        => $this->signalLowBurstiness($sentLengths),
            'low_punctuation'       => $this->signalLowPunctuation($text, $words),
            'high_avg_word_length'  => $this->signalHighAvgWordLength($words),
            'low_type_token_ratio'  => $this->signalLowTypeTokenRatio($words),
        ];

        // Weighted sum → 0-100 probability
        $score = 0.0;
        foreach (self::SIGNALS as $key => $weight) {
            $score += ($signals[$key]['value'] ?? 0.0) * $weight * 100;
        }
        $score = min(100, max(0, round($score, 1)));

        $verdict = match (true) {
            $score >= 75 => 'ai',
            $score >= 50 => 'likely_ai',
            $score >= 30 => 'uncertain',
            default      => 'human',
        };

        $label = match ($verdict) {
            'ai'       => 'Likely AI-Generated',
            'likely_ai'=> 'Possibly AI-Assisted',
            'uncertain'=> 'Uncertain — Mixed Signals',
            default    => 'Likely Human-Written',
        };

        $description = match ($verdict) {
            'ai'       => 'The text shows strong statistical patterns associated with AI-generated writing. Manual review recommended.',
            'likely_ai'=> 'Several signals suggest AI involvement, but the evidence is not conclusive. Consider requesting the author to verify.',
            'uncertain'=> 'The text shows a mix of human and AI writing characteristics. No confident determination can be made.',
            default    => 'The text shows natural variation patterns more typical of human authorship.',
        };

        // Build human-readable signal breakdown
        $breakdown = [];
        foreach ($signals as $key => $sig) {
            $breakdown[] = [
                'signal'      => $key,
                'label'       => $sig['label'],
                'value'       => round($sig['value'] * 100, 1),   // 0-100
                'weight'      => self::SIGNALS[$key] * 100,
                'finding'     => $sig['finding'],
                'points_to'   => $sig['value'] >= 0.5 ? 'ai' : 'human',
            ];
        }

        // Sort: highest contribution first
        usort($breakdown, fn ($a, $b) =>
            ($b['value'] * $b['weight']) <=> ($a['value'] * $a['weight'])
        );

        return [
            'score'       => $score,
            'verdict'     => $verdict,
            'label'       => $label,
            'description' => $description,
            'signals'     => $breakdown,
        ];
    }

    // ── Signal implementations ────────────────────────────────────────────────

    /**
     * AI sentences tend to have very similar lengths (low coefficient of variation).
     * Returns high value when sentence lengths are uniform.
     */
    private function signalSentenceUniformity(array $lengths): array
    {
        if (count($lengths) < 3) {
            return ['label' => 'Sentence Uniformity', 'value' => 0.5, 'finding' => 'Too few sentences to measure'];
        }
        $mean = array_sum($lengths) / count($lengths);
        if ($mean == 0) {
            return ['label' => 'Sentence Uniformity', 'value' => 0.5, 'finding' => 'Unable to compute'];
        }
        $variance = array_sum(array_map(fn ($l) => ($l - $mean) ** 2, $lengths)) / count($lengths);
        $cv = sqrt($variance) / $mean;   // coefficient of variation; human ≈ 0.4-0.7, AI ≈ 0.1-0.3

        $value = max(0.0, min(1.0, 1.0 - ($cv / 0.55)));
        $finding = sprintf('Sentence length CV = %.2f (lower = more uniform, more AI-like)', $cv);

        return ['label' => 'Sentence Uniformity', 'value' => $value, 'finding' => $finding];
    }

    /**
     * Count how many known AI filler phrases appear per 100 words.
     * Returns high value when density is high.
     */
    private function signalFillerDensity(string $text, array $words): array
    {
        $lower = strtolower($text);
        $count = 0;
        $found = [];
        foreach (self::FILLER_PHRASES as $phrase) {
            $n = substr_count($lower, $phrase);
            if ($n > 0) {
                $count += $n;
                $found[] = '"'.$phrase.'" ×'.$n;
            }
        }
        $wordCount = max(1, count($words));
        $density   = ($count / $wordCount) * 100;   // per 100 words
        $value     = min(1.0, $density / 3.0);        // 3+ per 100 words → score 1.0

        $finding = $count === 0
            ? 'No common AI filler phrases detected'
            : 'Found '.implode(', ', array_slice($found, 0, 5)).(count($found) > 5 ? ' …' : '');

        return ['label' => 'AI Filler Phrases', 'value' => $value, 'finding' => $finding];
    }

    /**
     * "Burstiness" measures whether the text alternates between short and long sentences.
     * Human writing has high burstiness; AI prose tends to stay flat.
     * Returns high value when burstiness is LOW (AI-like).
     */
    private function signalLowBurstiness(array $lengths): array
    {
        if (count($lengths) < 4) {
            return ['label' => 'Writing Burstiness', 'value' => 0.4, 'finding' => 'Too few sentences'];
        }
        $mean = array_sum($lengths) / count($lengths);
        $sd   = sqrt(array_sum(array_map(fn ($l) => ($l - $mean) ** 2, $lengths)) / count($lengths));
        // Burstiness B = (sd - mean) / (sd + mean)  range [-1, 1]; human ≈ 0.0-0.6, AI ≈ -0.3-0.1
        $b = ($mean + $sd) > 0 ? ($sd - $mean) / ($sd + $mean) : 0;
        // Map: low B (AI-like) → high value. B=0.6 → value≈0, B=-0.3 → value≈1
        $value = max(0.0, min(1.0, 1.0 - (($b + 0.3) / 0.9)));
        $finding = sprintf('Burstiness index = %.3f (human range 0.0–0.6; AI range −0.3–0.1)', $b);

        return ['label' => 'Writing Burstiness', 'value' => $value, 'finding' => $finding];
    }

    /**
     * AI tends to write "clean" prose with fewer commas, semicolons, dashes, and ellipses.
     * Returns high value when punctuation density is LOW.
     */
    private function signalLowPunctuation(string $text, array $words): array
    {
        $marks     = preg_match_all('/[,;:\-–—…!?]/', $text, $_);
        $wordCount = max(1, count($words));
        $density   = ($marks / $wordCount) * 100;      // per 100 words
        // Human prose: ~8-20 per 100 words. AI: ~2-7 per 100 words.
        $value = max(0.0, min(1.0, 1.0 - ($density / 10.0)));
        $finding = sprintf('%.1f punctuation marks per 100 words (human avg ~12, AI avg ~5)', $density);

        return ['label' => 'Punctuation Density', 'value' => $value, 'finding' => $finding];
    }

    /**
     * AI tends to slightly prefer longer, more formal words.
     * Returns high value when average word length is high.
     */
    private function signalHighAvgWordLength(array $words): array
    {
        if (empty($words)) {
            return ['label' => 'Average Word Length', 'value' => 0.5, 'finding' => 'No words found'];
        }
        $avg = array_sum(array_map('strlen', $words)) / count($words);
        // Human academic avg: ~4.5-5.5 chars. AI: ~5.5-6.5 chars.
        $value = max(0.0, min(1.0, ($avg - 4.5) / 2.5));
        $finding = sprintf('Average word length = %.2f characters (human ~5.0, AI ~6.0)', $avg);

        return ['label' => 'Average Word Length', 'value' => $value, 'finding' => $finding];
    }

    /**
     * Type-Token Ratio (unique words / total words).
     * Surprisingly, AI text often has a *lower* TTR because it uses varied vocabulary
     * but across longer, repetitive documents. For shorter texts AI TTR is similar to human.
     * We invert: very low TTR → AI signal.
     */
    private function signalLowTypeTokenRatio(array $words): array
    {
        if (count($words) < 10) {
            return ['label' => 'Vocabulary Variety', 'value' => 0.5, 'finding' => 'Too few words'];
        }
        $unique = count(array_unique(array_map('strtolower', $words)));
        $ttr    = $unique / count($words);
        // TTR < 0.4 is suspiciously repetitive; > 0.7 is very varied (human).
        $value = max(0.0, min(1.0, 1.0 - (($ttr - 0.3) / 0.5)));
        $finding = sprintf(
            '%d unique / %d total words = TTR %.2f (lower = more repetitive)',
            $unique, count($words), $ttr
        );

        return ['label' => 'Vocabulary Variety', 'value' => $value, 'finding' => $finding];
    }

    // ── Text tokenisers ───────────────────────────────────────────────────────

    private function tokenizeSentences(string $text): array
    {
        // Split on . ? ! followed by space or end-of-string
        $parts = preg_split('/(?<=[.?!])\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        return array_filter($parts, fn ($s) => strlen(trim($s)) > 0);
    }

    private function tokenizeWords(string $text): array
    {
        preg_match_all('/\b[a-zA-Z]{2,}\b/', $text, $m);
        return $m[0];
    }

    // ── String similarity ─────────────────────────────────────────────────────

    private function similarity(string $a, string $b): float
    {
        $a = strtolower(preg_replace('/\s+/', ' ', trim($a)));
        $b = strtolower(preg_replace('/\s+/', ' ', trim($b)));
        if ($a === '' || $b === '') {
            return 0.0;
        }
        similar_text($a, $b, $percent);
        return $percent;
    }
}
