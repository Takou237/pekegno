<?php

namespace App\Services;

use App\Models\ExamAttempt;
use App\Models\ExamQuestion;

/**
 * Correction côté serveur des examens QCM : le score est calculé à partir des
 * bonnes réponses stockées en base, jamais d'une valeur envoyée par le client.
 */
class ExamGradingService
{
    public function grade(ExamAttempt $attempt): ExamAttempt
    {
        $attempt->loadMissing('exam.questions.choices', 'answers');

        $answersByQuestion = $attempt->answers->keyBy('question_id');
        $exam = $attempt->exam;

        $totalPoints = 0;
        $earnedPoints = 0;

        foreach ($exam->questions as $question) {
            $points = (int) $question->points;
            $totalPoints += $points;

            $answer = $answersByQuestion->get($question->id);
            if (! $answer) {
                continue;
            }

            $correctIds = $question->choices
                ->where('is_correct', true)
                ->pluck('id')
                ->sort()
                ->values()
                ->all();

            $validChoiceIds = $question->choices->pluck('id')->all();
            $chosenIds = collect($answer->choice_ids ?? [])
                ->filter(fn ($id) => in_array($id, $validChoiceIds, true))
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($this->isCorrect($question, $correctIds, $chosenIds)) {
                $earnedPoints += $points;
            }
        }

        $score = $totalPoints > 0 ? round($earnedPoints * 100 / $totalPoints, 2) : 0.0;

        $attempt->update([
            'score' => $score,
            'passed' => $score >= (float) $exam->pass_score,
            'submitted_at' => now(),
        ]);

        return $attempt->refresh();
    }

    /**
     * @param  list<string>  $correctIds
     * @param  list<string>  $chosenIds
     */
    private function isCorrect(ExamQuestion $question, array $correctIds, array $chosenIds): bool
    {
        if ($correctIds === []) {
            return false;
        }

        if ($question->type === ExamQuestion::TYPE_SINGLE) {
            return count($chosenIds) === 1 && $chosenIds === $correctIds;
        }

        return $chosenIds === $correctIds;
    }
}
