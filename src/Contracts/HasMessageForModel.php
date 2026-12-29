<?php

declare(strict_types=1);

namespace Prism\Prism\Contracts;

use Throwable;

/**
 * An exception whose message is written for the model.
 *
 * When a tool throws, the model reads a fixed text and the exception is
 * reported. An exception with this interface is the answer of the tool
 * instead: its message goes to the model and to a streaming client, and it is
 * not reported.
 *
 * Write the whole message yourself. Never put the message of another exception
 * in it, nor anything else you did not choose: a database error or an HTTP
 * error can hold keys, addresses and personal data, and the model may repeat
 * them. Give the other exception as the previous one if you want to keep it.
 * Prism never reads that one.
 *
 * Text that a remote tool returned as its result may be used if the package
 * framed it as outside text and limited its size; the message of a caught
 * exception never.
 */
interface HasMessageForModel extends Throwable {}
