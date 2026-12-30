<?php
namespace Mortise\Runtime;

/**
 * Ends a page early: notFound(), redirect() or invalid().
 * An Error, so that a catch (\Exception) around sending mail cannot swallow the redirect.
 */
abstract class Signal extends \Error {}
