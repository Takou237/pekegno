<?php

namespace App\Services;

use App\Models\ExamAttempt;
use App\Models\ExamQuestion;

/**
 * Correction côté serveur des examens QCM : le score est calculé à partir des
 * bonnes réponses stockées en base, jamais d'une valeur envoyée par le client.
 *
 * Barème (réunion du 23/12) :
 * - choix unique : tous les points si la seule case cochée est la bonne ;
 * - choix multiple : points partiels = points × (bonnes cochées − mauvaises
 *   cochées) / nombre de bonnes réponses, jamais en dessous de 0. Cocher
 *   toutes les cases ne rapporte donc rien.
 */
class ExamGradingService
{
    public function grade(ExamAttempt $attempt): ExamAttempt
    {
        $result = $this->breakdown($attempt);

        $attempt->update([
            'score' => $result['score'],
            'passed' => $result['score'] >= (float) $attempt->exam->pass_score,
            'submitted_at' => now(),
            'current_position' => null,
            'question_started_at' => null,
        ]);

        return $attempt->refresh();
    }

    /**
     * Détail de la correction : points obtenus par question, total et score %.
     *
     * @return array{earned_points: float, total_points: int, score: float, questions: list<array{question: ExamQuestion, chosen_ids: list<string>, correct_ids: list<string>, earned: float}>}
     */
    public function breakdown(ExamAttempt $attempt): array
    {
        $attempt->loadMissing('exam.questions.choices', 'answers');

        $answersByQuestion = $attempt->answers->keyBy('question_id');

        $totalPoints = 0;
        $earnedPoints = 0.0;
        $questions = [];

        foreach ($attempt->exam->questions as $question) {
            $points = (int) $question->points;
            $totalPoints += $points;

            $correctIds = $question->choices
                ->where('is_correct', true)
                ->pluck('id')
                ->sort()
                ->values()
                ->all();

            $validChoiceIds = $question->choices->pluck('id')->all();
            $answer = $answersByQuestion->get($question->id);
            $chosenIds = collect($answer?->choice_ids ?? [])
                ->filter(fn ($id) => in_array($id, $validChoiceIds, true))
                ->unique()
                ->sort()
                ->values()
                ->all();

            $earned = round($points * $this->ratio($question, $correctIds, $chosenIds), 2);
            $earnedPoints += $earned;

            $questions[] = [
                'question' => $question,
                'chosen_ids' => $chosenIds,
                'correct_ids' => $correctIds,
                'earned' => $earned,
            ];
        }

        $earnedPoints = round($earnedPoints, 2);
        $score = $totalPoints > 0 ? round(min(100, $earnedPoints * 100 / $totalPoints), 2) : 0.0;

        return [
            'earned_points' => $earnedPoints,
            'total_points' => $totalPoints,
            'score' => $score,
            'questions' => $questions,
        ];
    }

    /**
     * Part des points obtenue sur la question, entre 0 et 1.
     *
     * @param  list<string>  $correctIds
     * @param  list<string>  $chosenIds
     */
    private function ratio(ExamQuestion $question, array $correctIds, array $chosenIds): float
    {
        if ($correctIds === [] || $chosenIds === []) {
            return 0.0;
        }

        if ($question->type === ExamQuestion::TYPE_SINGLE) {
            return count($chosenIds) === 1 && $chosenIds === $correctIds ? 1.0 : 0.0;
        }

        $good = count(array_intersect($chosenIds, $correctIds));
        $wrong = count($chosenIds) - $good;

        return max(0.0, ($good - $wrong) / count($correctIds));
    }
}
