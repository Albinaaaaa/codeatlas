<?php

namespace App\Research;

use App\Models\ResearchExperiment;
use App\Models\ThesisExperimentAttempt;
use App\RepositoryScanning\ReadSnapshotEvidence;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

final class AiEvaluationInput
{
    public function __construct(private readonly DatasetValidator $validator,
        private readonly ReadSnapshotEvidence $evidence, private readonly ManualEvaluation $manual) {}

    /** @return array<string, array<string, mixed>> */
    public function questions(ResearchExperiment $experiment, bool $allowUnavailableEvidence = false): array
    {
        $dataset = $experiment->dataset;
        if ($dataset->status !== 'frozen' || $dataset->project_id !== $experiment->project_id
            || ! is_string($dataset->frozen_path) || ! Storage::disk('thesis_research')->exists($dataset->frozen_path)) {
            throw new InvalidArgumentException('Frozen dataset is unavailable.');
        }
        if ($allowUnavailableEvidence) {
            $raw = Storage::disk('thesis_research')->get($dataset->frozen_path);
            $sha = hash('sha256', $raw);
            if (! hash_equals($experiment->dataset_sha256, $sha) || ! hash_equals((string) $dataset->frozen_sha256, $sha)) {
                throw new InvalidArgumentException('Frozen dataset integrity could not be verified.');
            }
            $questions = [];
            foreach (explode("\n", trim($raw)) as $line) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $questions[$row['question_id']] = $row;
            }

            return $questions;
        }
        $validated = $this->validator->validate(Storage::disk('thesis_research')->path($dataset->frozen_path));
        if ($validated['errors'] !== [] || ! hash_equals($experiment->dataset_sha256, $validated['dataset_sha256'])
            || ! hash_equals((string) $dataset->frozen_sha256, $validated['dataset_sha256'])) {
            throw new InvalidArgumentException('Frozen dataset integrity could not be verified.');
        }
        $questions = [];
        foreach ($validated['questions'] as $question) {
            $questions[$question->id] = $question->evaluationData();
        }

        return $questions;
    }

    /** @return array<string, mixed> */
    public function prepare(ResearchExperiment $experiment, ThesisExperimentAttempt $attempt, string $scope, bool $allowUnavailableEvidence = false): array
    {
        // The complete dataset was validated when planning. Recheck its frozen bytes,
        // then read only this question's evidence rather than every question's files per job.
        $dataset = $experiment->dataset;
        if ($dataset->status !== 'frozen' || $dataset->project_id !== $experiment->project_id || ! is_string($dataset->frozen_path)
            || ! Storage::disk('thesis_research')->exists($dataset->frozen_path)) {
            throw new InvalidArgumentException('Frozen dataset is unavailable.');
        }
        $raw = Storage::disk('thesis_research')->get($dataset->frozen_path);
        $sha = hash('sha256', $raw);
        if (! hash_equals($experiment->dataset_sha256, $sha) || ! hash_equals((string) $dataset->frozen_sha256, $sha)) {
            throw new InvalidArgumentException('Frozen dataset integrity could not be verified.');
        }
        $question = null;
        foreach (explode("\n", trim($raw)) as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (($row['question_id'] ?? null) === $attempt->question_id) {
                $question = $row;
                break;
            }
        }
        $details = $attempt->details();
        $answer = $details['inference']['answer'] ?? null;
        if ($question === null || $attempt->project_id !== $experiment->project_id
            || $attempt->experiment_key !== $experiment->experiment_identity
            || $attempt->dataset_sha256 !== $experiment->dataset_sha256
            || $attempt->project_revision_id !== $question['revision_id']
            || $attempt->revision_fingerprint !== $question['revision_fingerprint']
            || ($details['dataset_question'] ?? null) !== $question
            || ! is_string($answer) || trim($answer) === ''
            || $attempt->status !== ($scope === 'primary' ? 'successful' : 'incomplete')) {
            throw new InvalidArgumentException('The saved answer does not match an eligible frozen case.');
        }
        $evidence = [];
        $unavailable = [];
        foreach ($question['evidence'] as $span) {
            try {
                if ($attempt->revision === null) {
                    throw new InvalidArgumentException('Frozen revision is unavailable.');
                }
                $evidence[] = $this->evidence->read($attempt->revision, $question['revision_fingerprint'],
                    $span['path'], $span['start_line'], $span['end_line']);
            } catch (InvalidArgumentException $exception) {
                if (! $allowUnavailableEvidence) {
                    throw $exception;
                }
                $unavailable[] = [...$span, 'reason' => $exception->getMessage()];
            }
        }

        // Whitelist content; never serialize an attempt, its inference configuration or retrieval context.
        return [...($allowUnavailableEvidence ? ['answer_id' => $attempt->attempt_id,
            'revision_id' => $question['revision_id'], 'revision_fingerprint' => $question['revision_fingerprint'],
            'verification' => $question['verification'], 'unavailable_evidence' => $unavailable] : []),
            'case_identifier' => $this->manual->identifier($attempt), 'question' => $question['question'],
            'reference_answer' => $question['reference_answer'], 'required_facts' => $question['required_facts'],
            'rubric' => ['version' => ManualEvaluation::RUBRIC, 'scores' => ManualEvaluation::SCORES,
                'question_rubric' => array_intersect_key($question, array_flip(['grading_rubric', 'rubric', 'score_rubric'])) ?: null],
            'ground_truth_evidence' => $evidence, 'generated_answer' => $answer,
            'assessment_scope' => $scope, 'answer_is_truncated' => $scope === 'diagnostic'];
    }
}
