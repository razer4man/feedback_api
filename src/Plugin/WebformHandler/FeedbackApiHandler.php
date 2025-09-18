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
  public function submitForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $webform_submission) {
    // Get some data from the form
    $data = $webform_submission->getData();

    // Extract the required fields
    $grade = $data['grade'] ?? '';
    $comment = $data['comment'] ?? '';
    $offers = $data['offers'] ?? '';

    // Get id_sms grom the GET-parameter
    $current_request = $this->requestStack->getCurrentRequest();
    $id_sms = $current_request->query->get('id_sms', ''); // '' - default value

    // For get the form's ID save a submission if not
    if (!$webform_submission->id()) {
      $webform_submission->save();
    }

    $submission_id = $webform_submission->id();

    // In case of the form's ID are not declared
    if (!$submission_id) {
      $submission_id = 'TEMP_' . uniqid();
      \Drupal::logger('feedback_api')->warning('Submission ID not available, using temporary ID: @id', ['@id' => $submission_id]);
    }

    // Get current date and time
    $sysTime = date('d.m.Y H:i:s');

    // Make an XML message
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

    // Initialization of cURL
    $ch = curl_init();

    // Set cURL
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

    // Make a request
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);

    // Close the connection
    curl_close($ch);

    // Logging
    if ($curl_error) {
      \Drupal::logger('feedback_api')->error('cURL error: @error', ['@error' => $curl_error]);
    } elseif ($http_code >= 200 && $http_code < 300) {
      \Drupal::logger('feedback_api')->notice('Feedback sent successfully. Submission ID: @sid, id_sms: @sms, HTTP @code', [
        '@sid' => $submission_id,
        '@sms' => $id_sms,
        '@code' => $http_code,
      ]);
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