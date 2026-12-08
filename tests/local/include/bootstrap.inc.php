<?
set_include_path(get_include_path() . PATH_SEPARATOR . "../../include");
require_once("header.inc.php");

if (!Z_ENV_TESTING_SITE) {
	throw new Exception("Tests can be run only on testing site");
}

const TEST_LIVE_QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/123456789012/live.fifo';
const TEST_BACKFILL_QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/123456789012/backfill.fifo';
const TEST_INDEXING_QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/123456789012/indexing.fifo';

const TEST_GENERATION_QUEUES = [
	1 => TEST_LIVE_QUEUE_URL,
	2 => TEST_BACKFILL_QUEUE_URL,
	3 => 'https://sqs.us-east-1.amazonaws.com/123456789012/upgrade.fifo'
];

function setTestAWSSDK(\Aws\Sdk $sdk) {
	Z_Core::$AWS = $sdk;
	// The next SQS call must use this mock (or the restored SDK).
	(new ReflectionProperty(Z_SQS::class, 'sqs'))->setValue(null, null);
}
