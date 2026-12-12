// The button on Settings > Media: one request for each image that was in the library before Burnish, one at a time.
( function () {
  'use strict';

  const { __, _n, sprintf } = wp.i18n;
  const find = ( name ) => document.getElementById( 'burnish-library-' + name );
  const start = find( 'start' );
  const stop = find( 'stop' );
  const bar = find( 'progress' );
  const status = find( 'status' );
  let left = window.BurnishPending || [];
  if ( ! start || ! left.length ) {
    return;
  }
  let stopped = false;

  /** Bytes as WordPress writes them: 965 KB, 4.2 MB. */
  function size( bytes ) {
    const mb = 1024 * 1024;
    if ( bytes >= mb ) {
      /* translators: %s: a number of megabytes. */
      return sprintf( __( '%s MB', 'burnish' ), ( bytes / mb ).toFixed( 1 ) );
    }
    /* translators: %d: a number of kilobytes. */
    return sprintf( __( '%d KB', 'burnish' ), Math.round( bytes / 1024 ) );
  }

  function images( count ) {
    /* translators: %d: a number of images. */
    return sprintf( _n( '%d image', '%d images', count, 'burnish' ), count );
  }

  function say( text ) {
    status.textContent = text;
    wp.a11y.speak( text );
  }

  async function run() {
    let done = 0;
    let failed = 0;
    let saved = 0;
    const ids = left;
    stopped = false;
    bar.max = ids.length;
    bar.value = 0;
    start.hidden = true;
    stop.hidden = false;
    bar.hidden = false;
    for ( const id of ids ) {
      if ( stopped ) {
        break;
      }
      try {
        const answer = await wp.apiFetch( { path: '/burnish/v1/optimize/' + id, method: 'POST' } );
        if ( answer.status === 'missing' || answer.status === 'no-pngquant' ) {
          failed++;
        } else {
          done++;
          saved += answer.saved;
        }
      } catch {
        failed++;
      }
      bar.value = done + failed;
      /* translators: 1: how many images are done. 2: how many there are. */
      status.textContent = sprintf( __( '%1$d of %2$d images', 'burnish' ), done + failed, ids.length );
    }
    stop.hidden = true;
    bar.hidden = true;

    /* translators: 1: such as "3 images". 2: a file size, such as 965 KB. */
    let text = sprintf( __( 'Done: %1$s, %2$s saved.', 'burnish' ), images( done ), size( saved ) );
    left = ids.slice( done + failed );
    if ( left.length ) {
      /* translators: %d: a number of images. */
      start.textContent = sprintf( _n( 'Optimize %d image', 'Optimize %d images', left.length, 'burnish' ), left.length );
      start.hidden = false;
      /* translators: 1: such as "3 images". 2: a file size, such as 965 KB. */
      text = sprintf( __( 'Stopped after %1$s, %2$s saved.', 'burnish' ), images( done ), size( saved ) );
    }
    if ( failed ) {
      /* translators: %d: a number of images. */
      text += ' ' + sprintf( _n( '%d could not be done.', '%d could not be done.', failed, 'burnish' ), failed );
    }
    say( text );
  }

  start.addEventListener( 'click', run );
  stop.addEventListener( 'click', function () {
    stopped = true;
    stop.hidden = true;
  } );
}() );
