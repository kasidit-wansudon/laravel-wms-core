<?php

namespace WMS\Exceptions;

/** What arrived does not fit the purchase order, or a known delivery note came back with other quantities. */
final class DeliveryMismatch extends WMSException {}
