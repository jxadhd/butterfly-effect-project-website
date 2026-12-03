<?php

declare(strict_types=1);

namespace Drupal\bfep\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\bfep\Admin\AdminFormat;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Staff decision and onboarding workflow for one volunteer application.
 */
final class VolunteerReviewForm extends AdminRecordFormBase {

  protected int $volunteerId = 0;
  protected object $volunteer;

  public function getFormId(): string {
    return 'bfep_volunteer_review_form';
  }

  protected function nextPendingId(int $currentId): ?int {
    $id = $this->bfdb()->query("
      SELECT id FROM volunteers
      WHERE accepted IS NULL AND id <> :id
      ORDER BY created_at ASC NULLS LAST, id ASC
      LIMIT 1
    ", [':id' => $currentId])->fetchField();
    return $id === FALSE ? NULL : (int) $id;
  }

  protected function reviewRoute(int $id): array {
    return ['bfep.admin_volunteer_review', ['volunteer_id' => $id]];
  }

  public function buildForm(array $form, FormStateInterface $form_state, $volunteer_id = NULL): array {
    $this->volunteerId = (int) $volunteer_id;
    $db = $this->bfdb();
    $this->volunteer = $db->select('volunteers', 'v')->fields('v')->condition('id', $this->volunteerId)->execute()->fetchObject();
    if (!$this->volunteer) {
      throw new NotFoundHttpException();
    }

    $interest_rows = $db->query("\n      SELECT i.name\n      FROM volunteer_interests vi\n      INNER JOIN interest_areas i ON i.id = vi.interest_area_id\n      WHERE vi.volunteer_id = :id\n      ORDER BY i.name\n    ", [':id' => $this->volunteerId])->fetchCol();

    $form['#attached']['library'][] = 'bfep/admin';
    $form['application'] = ['#type' => 'details', '#title' => $this->t('Application'), '#open' => TRUE];
    $form['application']['created'] = $this->dateItem('Submitted', $this->volunteer->submitted_at ?? $this->volunteer->created_at ?? NULL);
    $form['application']['name'] = $this->item('Name', $this->volunteer->full_name ?? NULL);
    $form['application']['email'] = $this->item('Email', $this->volunteer->email ?? NULL);
    $form['application']['hours'] = $this->item('Hours per week', $this->volunteer->hours_per_week ?? NULL);
    $form['application']['interests'] = $this->item('Interest areas', implode(', ', $interest_rows));
    $form['application']['skills'] = $this->item('Skills and experience', $this->volunteer->skills_experience ?? NULL);
    $form['application']['vouched'] = $this->item('Vouched for by', $this->volunteer->vouched_for_by ?? NULL);

    $accepted = $this->volunteer->accepted === NULL ? 'pending' : (!empty($this->volunteer->accepted) ? 'accepted' : 'not_accepted');
    $form['workflow'] = ['#type' => 'details', '#title' => $this->t('Volunteer workflow'), '#open' => TRUE];
    $form['workflow']['accepted'] = [
      '#type' => 'radios',
      '#title' => $this->t('Decision'),
      '#options' => ['pending' => $this->t('Pending'), 'accepted' => $this->t('Accepted'), 'not_accepted' => $this->t('Not accepted')],
      '#default_value' => $accepted,
    ];
    $form['workflow']['contacted'] = ['#type' => 'checkbox', '#title' => $this->t('Contacted'), '#default_value' => !empty($this->volunteer->contacted)];
    $form['workflow']['onboarded'] = ['#type' => 'checkbox', '#title' => $this->t('Onboarded'), '#default_value' => !empty($this->volunteer->onboarded)];

    $this->addActions($form, (string) $this->t('Save volunteer'), (string) $this->t('Back to volunteers'), 'bfep.admin_volunteers');
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('onboarded') && $form_state->getValue('accepted') !== 'accepted') {
      $form_state->setErrorByName('onboarded', $this->t('A volunteer must be accepted before they can be marked onboarded.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // PDO's pgsql driver binds PHP FALSE as '' (invalid for boolean columns),
    // so booleans are passed as 'true'/'false' strings, as in the other forms.
    $accepted_value = match ($form_state->getValue('accepted')) {
      'accepted' => 'true',
      'not_accepted' => 'false',
      default => NULL,
    };
    $fields = [
      'accepted' => $accepted_value,
      'contacted' => !empty($form_state->getValue('contacted')) ? 'true' : 'false',
      'onboarded' => !empty($form_state->getValue('onboarded')) ? 'true' : 'false',
    ];
    try {
      $this->bfdb()->update('volunteers')
        ->fields($fields)
        ->condition('id', $this->volunteerId)
        ->execute();
    }
    catch (\Throwable $exception) {
      $this->reportSaveFailure($form_state, $exception, 'volunteer ' . $this->volunteerId);
      return;
    }
    $this->auditLogger->record('updated', 'volunteer', $this->volunteerId, AdminFormat::changedKeys((array) $this->volunteer, $fields));
    $this->messenger()->addStatus($this->t('Volunteer workflow saved for <a href=":url">@name</a>.', [
      ':url' => $this->recordUrl($this->volunteerId),
      '@name' => trim((string) ($this->volunteer->full_name ?? '')) ?: $this->t('volunteer #@id', ['@id' => $this->volunteerId]),
    ]));
    $this->redirectAfterSave($form_state, $this->volunteerId, 'bfep.admin_volunteers');
  }

}
