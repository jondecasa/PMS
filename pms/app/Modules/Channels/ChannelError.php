<?php

namespace App\Modules\Channels;

/** Fallo al hablar con Channex o al procesar algo que viene de él. El mensaje es para la recepción. */
class ChannelError extends \RuntimeException {}
