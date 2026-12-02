/*
 * Renders a checkout message into an element. Only the markup the server allows becomes elements: strong tags and
 * links whose address uses a WordPress default link protocol or has no protocol. A link with any other address
 * shows only its text. Everything else is shown as text.
 */
(function (global) {
  var TOKEN = /(<a href="[^"<>]*">|<\/a>|<strong>|<\/strong>)/;
  var LINK = /^<a href="([^"<>]*)">$/;
  var CLOSE = /^<\/(a|strong)>$/;
  var SAFE_URL = /^(?:(?:https?|ftps?|mailto|news|irc6?|ircs|gopher|nntp|feed|telnet|mms|rtsp|sms|svn|tel|fax|xmpp|webcal|urn):|[^:\/?#]*(?:[\/?#]|$))/i;

  /**
   * Replaces the content of an element with a message, keeping only links and strong tags.
   *
   * @param  {Element} element The element to fill.
   * @param  {string}  message The message, possibly containing allowed markup.
   * @return {Element} The element.
   */
  function render(element, message) {
    if (!element) {
      return element;
    }

    var doc = element.ownerDocument;
    var decoder = doc.createElement('textarea');
    var parent = element;
    var open = [];

    /**
     * Decodes character references in a string without interpreting any markup.
     *
     * @param  {string} value The string to decode.
     * @return {string} The decoded string.
     */
    function decode(value) {
      decoder.innerHTML = value;

      return decoder.value;
    }

    /**
     * Records an opened tag so its closing tag can be matched, moving into the element when one is given.
     *
     * @param {string}       tag  The tag name.
     * @param {Element|null} node The element created for the tag, or null when the tag is dropped.
     */
    function enter(tag, node) {
      open.push({ tag: tag, parent: parent });

      if (node) {
        parent.appendChild(node);
        parent = node;
      }
    }

    element.textContent = '';

    String(message).split(TOKEN).forEach(function (part) {
      var link = part.match(LINK);
      var close = part.match(CLOSE);

      if (!part) {
        return;
      }

      if (link) {
        var href = decode(link[1]);
        var anchor = null;

        if (SAFE_URL.test(href)) {
          anchor = doc.createElement('a');
          anchor.setAttribute('href', href);
        }

        enter('a', anchor);
      } else if (part === '<strong>') {
        enter('strong', doc.createElement('strong'));
      } else if (close && open.length && open[open.length - 1].tag === close[1]) {
        parent = open.pop().parent;
      } else {
        parent.appendChild(doc.createTextNode(decode(part)));
      }
    });

    return element;
  }

  global.MeprSafeMessage = { render: render };
})(window);
