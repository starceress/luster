<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The spam questions row editor, shared by Settings (Spam Filtering, the
 collective's questions) and the Security Questions on a listing's Forms tab. One row per
 question: the question, and its accepted answers separated by commas.
 Expects $qRows, a list of ['question' => string, 'answers' => string], drawn
 as given. Add Question and Remove are handled in admin.js (data-q-*), which
 copies the empty row in the <template>. FormQuestionsController saves it.

 Each row is numbered by CSS (a counter on .q-row), in page order, the same
 way FormQuestions::fromEditor() counts rows in its "Question 3 ..." messages,
 so the number stays right as rows are added and removed.
*/

use Luster\Core\View;
use Luster\Support\FormQuestions;

$qQuestionMax = FormQuestions::MAX_QUESTION_LENGTH;
?>
<div class="q-editor" data-q-editor>
  <div class="q-rows" data-q-rows>
    <?php foreach ($qRows as $qRow): ?>
    <div class="q-row" data-q-row>
      <label class="q-field q-field--question">
        <span class="q-field-label">Question</span>
        <input type="text" name="q_question[]" class="form" placeholder="Question" aria-label="Question"
               maxlength="<?= $qQuestionMax ?>" value="<?= View::e($qRow['question']) ?>">
      </label>
      <label class="q-field q-field--answers">
        <span class="q-field-label">Accepted answers <span class="q-field-note">separated by commas</span></span>
        <input type="text" name="q_answers[]" class="form" placeholder="Accepted answers"
               aria-label="Accepted answers, separated by commas" value="<?= View::e($qRow['answers']) ?>">
      </label>
      <button type="button" class="btn btn-quaternary btn-sm q-remove-btn" data-q-remove
              aria-label="Remove this question" title="Remove this question"><?= View::icon('delete') ?></button>
    </div>
    <?php endforeach; ?>
  </div>
  <template data-q-template>
    <div class="q-row" data-q-row>
      <label class="q-field q-field--question">
        <span class="q-field-label">Question</span>
        <input type="text" name="q_question[]" class="form" placeholder="Question" aria-label="Question"
               maxlength="<?= $qQuestionMax ?>">
      </label>
      <label class="q-field q-field--answers">
        <span class="q-field-label">Accepted answers <span class="q-field-note">separated by commas</span></span>
        <input type="text" name="q_answers[]" class="form" placeholder="Accepted answers"
               aria-label="Accepted answers, separated by commas">
      </label>
      <button type="button" class="btn btn-quaternary btn-sm q-remove-btn" data-q-remove
              aria-label="Remove this question" title="Remove this question"><?= View::icon('delete') ?></button>
    </div>
  </template>
  <button type="button" class="btn btn-tertiary btn-sm q-add-btn" data-q-add><?= View::icon('add') ?> Add Question</button>
</div>
