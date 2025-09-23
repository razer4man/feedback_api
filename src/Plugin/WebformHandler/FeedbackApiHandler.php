<?php

namespace Drupal\feedback_api\Plugin\WebformHandler;

use Drupal\Core\Form\FormStateInterface;
use Drupal\webform\Plugin\WebformHandlerBase;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends feedback data to external API via cURL with full XML structure.
 *
 * @WebformHandler(
 *   id = "feedback_api_handler",
 *   label = @Translation("Send to External API (Full XML + id_sms)"),
 *   description = @Translation("Sends form data to external API with full XML structure and id_sms from URL."),
 *   category = @Translation("Custom"),
 *   weight = 10
 * )
 */
class FeedbackApiHandler extends WebformHandlerBase {

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Constructs a FeedbackApiHandler object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, RequestStack $request_stack) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->requestStack = $request_stack;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('request_stack')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function alterForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
    // Get curent request
    $current_request = $this->requestStack->getCurrentRequest();
    $id_sms = $current_request->query->get('idSms', '');

    // Check for 'id_sms' into the form
    if (!isset($form['elements']['id_sms'])) {
      // Add hidden field
      $form['elements']['id_sms'] = [
        '#type' => 'hidden',
        '#title' => $this->t('ID SMS'),
        '#default_value' => $id_sms,
      ];
    } else {
      // If it is, set the value
      $form['elements']['id_sms']['#default_value'] = $id_sms;
    }
  }

/**
 * {@inheritdoc}
 */
public function submitForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
  // Get somedata from the form
  $data = $webform_submission->getData();

  // Get id_sms from the form
  $id_sms = $data['id_sms'] ?? '';

  if (empty($id_sms)) {
    \Drupal::messenger()->addError($this->t('ID SMS не указан. Отправка невозможна.'));
    $form_state->setRebuild();
    return;
  }

  // Get current form's ID
  $webform_id = $webform_submission->getWebform()->id();

  // Make a direct SQL request to the data table 
  $connection = \Drupal::database();
  $query = $connection->select('webform_submission_data', 'wsd')
    ->fields('wsd', ['sid'])
    ->condition('wsd.webform_id', $webform_id)
    ->condition('wsd.name', 'id_sms')
    ->condition('wsd.value', $id_sms);

  $existing_submission_ids = $query->execute()->fetchCol();

  $current_user = \Drupal::currentUser();
  $is_admin = $current_user->hasPermission('administer webform submission');

  if (!empty($existing_submission_ids) && !$is_admin) {
    \Drupal::messenger()->addError($this->t('Форма с ID SMS @id уже была отправлена. Повторная отправка невозможна.', [
      '@id' => $id_sms,
    ]));
    \Drupal::logger('feedback_api')->warning('Duplicate submission attempt by user @uid with id_sms: @id', [
      '@uid' => $current_user->id(),
      '@id' => $id_sms,
    ]);
    $form_state->setRebuild();
    return;
  }

  // Extract the rest of the fields
  $grade = $data['grade'] ?? '';
  $comment = $data['comment'] ?? '';
  $offers = $data['offers'] ?? '';

  // In case of the submission not yet preserved, then save it to get the ID
  if (!$webform_submission->id()) {
    $webform_submission->save();
  }

  $submission_id = $webform_submission->id();

  // In case of the ID is still not assigned
  if (!$submission_id) {
    $submission_id = 'TEMP_' . uniqid();
    \Drupal::logger('feedback_api')->warning('Submission ID not available, using temporary ID: @id', ['@id' => $submission_id]);
  }

  // Current date and time
  $sysTime = date('d.m.Y H:i:s');

  // XML
  $xml = <<<XML
  <?xml version="1.0" encoding="UTF-8"?>
  <body>
      <header>
          <branch>7</branch>
          <system>4</system>
          <code_msg>{$submission_id}</code_msg>
          <sysTime>{$sysTime}</sysTime>
          <name>SetQualityAssessmentRating</name>
          <isTest>0</isTest>
      </header>
      <params>
          <grade>{$grade}</grade>
          <comment><![CDATA[{$comment}]]></comment>
          <offers><![CDATA[{$offers}]]></offers>
          <id_sms>{$id_sms}</id_sms>
      </params>
  </body>
  XML;

  // cURL initialization
  $ch = curl_init();

  curl_setopt_array($ch, [
    CURLOPT_URL => '', // - feel with the API-endpoint
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $xml,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/xml; charset=UTF-8',
      'Content-Length: ' . strlen($xml),
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HEADER => false,
  ]);

  $response = curl_exec($ch);
  $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $curl_error = curl_error($ch);

  curl_close($ch);

  // Logging
  if ($curl_error) {
    \Drupal::logger('feedback_api')->error('cURL error: @error', ['@error' => $curl_error]);
  } elseif ($http_code >= 200 && $http_code < 300) {
    if (!empty($existing_submission_ids) && $is_admin) {
      \Drupal::logger('feedback_api')->notice('Admin @uid resent feedback with existing id_sms: @id. Submission ID: @sid, HTTP @code', [
        '@uid' => $current_user->id(),
        '@id' => $id_sms,
        '@sid' => $submission_id,
        '@code' => $http_code,
      ]);
      \Drupal::messenger()->addWarning($this->t('Форма с ID SMS @id была отправлена повторно (администратор).', ['@id' => $id_sms]));
    } else {
      \Drupal::logger('feedback_api')->notice('Feedback sent successfully. Submission ID: @sid, id_sms: @sms, HTTP @code', [
        '@sid' => $submission_id,
        '@sms' => $id_sms,
        '@code' => $http_code,
      ]);
      \Drupal::messenger()->addStatus($this->t('Спасибо! Ваши данные успешно отправлены.'));
    }
  } else {
    \Drupal::logger('feedback_api')->warning('API returned HTTP @code. Response: @response', [
      '@code' => $http_code,
      '@response' => substr($response, 0, 500),
    ]);
  }
}

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state) {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary() {
    return [
      $this->t('Sends feedback with full XML structure and id_sms from URL via cURL.'),
    ];
  }
}