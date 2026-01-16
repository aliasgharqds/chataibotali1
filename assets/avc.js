jQuery(function($){

  function escapeHtml(str){
    return String(str).replace(/[&<>"']/g, s => ({
      '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
    }[s]));
  }

  function addMsg($w, who, text, allowHtml=false){
    const cls = (who === 'user') ? 'avc-msg user' : 'avc-msg bot';
    let body = '';
    if(allowHtml){
      body = String(text || '');
    } else {
      body = escapeHtml(text || '').replace(/\n/g,'<br>');
    }
    const html = `<div class="${cls}">${body}</div>`;
    $w.find('.avc-messages').append(html);
    const el = $w.find('.avc-messages').get(0);
    if(el) el.scrollTop = el.scrollHeight;
  }

  function openPanel($w){ $w.addClass('open'); }
  function closePanel($w){
    $w.removeClass('open');
    hideOverlay($w);
    hideSending($w);
  }

  function showOverlay($w){
    $w.find('.avc-call-overlay').attr('aria-hidden','false').show();
  }
  function hideOverlay($w){
    $w.find('.avc-call-overlay').attr('aria-hidden','true').hide();
    $w.find('.avc-call-phone').val('');
  }

  function showSending($w, text){
    if(text){
      $w.find('.avc-connecting-title').text(text);
    }
    $w.find('.avc-connecting').attr('aria-hidden','false').show();
  }
  function hideSending($w){
    $w.find('.avc-connecting').attr('aria-hidden','true').hide();
  }

  function buildWhatsAppUrl(base, msg){
    if(!base) return '';
    const sep = (base.indexOf('?') === -1) ? '?' : '&';
    return base + sep + 'text=' + encodeURIComponent(msg);
  }

  // ✅ IMPORTANT: use document delegation (works even if widget loads later)
  $(document).on('click', '.avc-fab', function(){
    const $w = $(this).closest('.avc-widget');
    openPanel($w);

    if(!$w.data('greeted')){
      addMsg(
        $w,
        'bot',
        "Hi! How can I help you today?\nUse the buttons below to view vehicle details, chat on WhatsApp, or request a call back."
      );
      $w.data('greeted', true);
    }
  });

  $(document).on('click', '.avc-close', function(){
    closePanel($(this).closest('.avc-widget'));
  });

  $(document).on('click', '.avc-btn', function(){
    const $w = $(this).closest('.avc-widget');
    const action = $(this).data('action');
    const postId = $w.data('post-id');

    if(action === 'about_vehicle'){
      addMsg($w, 'user', (AVC.strings && AVC.strings.about_user) ? AVC.strings.about_user : 'Tell me about this vehicle');

      $.post(AVC.ajax_url, {
        action: 'avc_vehicle_summary',
        nonce: AVC.nonce,
        post_id: postId
      }).done(function(res){
        if(res && res.success && res.data && res.data.summary){
          addMsg($w, 'bot', res.data.summary, true);
        } else {
          addMsg($w, 'bot', (AVC.strings && AVC.strings.about_error) ? AVC.strings.about_error : 'Sorry, vehicle details are not available on this page.');
        }
      }).fail(function(){
        addMsg($w, 'bot', (AVC.strings && AVC.strings.server_error) ? AVC.strings.server_error : 'Server error. Please try again.');
      });
      return;
    }

    if(action === 'whatsapp'){
      const vehicle = document.title || 'Vehicle';
      const pageUrl = window.location.href;
      const msg = `Hi! I'm interested in this vehicle: ${vehicle}\n${pageUrl}\nPlease share availability, price, and export details.`;

      const base = $w.data('wa') || (AVC && AVC.whatsapp_link) || '';
      const url = buildWhatsAppUrl(base, msg);
      if(!url){
        addMsg($w, 'bot', 'WhatsApp link is not configured.');
        return;
      }
      window.open(url, '_blank', 'noopener');
      return;
    }

    if(action === 'callback'){
      addMsg($w, 'user', 'Request Call Back');
      showOverlay($w);
      $w.find('.avc-call-phone').focus();
      return;
    }
  });

  // Overlay actions
  $(document).on('click', '.avc-call-cancel', function(){
    hideOverlay($(this).closest('.avc-widget'));
  });

  $(document).on('click', '.avc-call-start', function(){
    const $w = $(this).closest('.avc-widget');
    const phone = ($w.find('.avc-call-phone').val() || '').trim();

    if(phone.length < 7){
      addMsg($w, 'bot', (AVC.strings && AVC.strings.phone_invalid) ? AVC.strings.phone_invalid : 'Please enter a valid phone number.');
      return;
    }

    hideOverlay($w);
    showSending($w, 'Sending your call back request to AlkadyCars agent...');

    const postId = $w.data('post-id');

    $.post(AVC.ajax_url, {
      action: 'avc_save_lead',
      nonce: AVC.nonce,
      post_id: postId,
      phone: phone,
      chat_note: 'Call Back Request'
    }).done(function(res){
      hideSending($w);
      if(res && res.success){
        const msg = (AVC.strings && AVC.strings.lead_thanks) ? AVC.strings.lead_thanks : 'Done ✅ Your request has been sent. Our agent will call you shortly.';
        addMsg($w, 'bot', msg);
      } else {
        addMsg($w, 'bot', (AVC.strings && AVC.strings.phone_invalid) ? AVC.strings.phone_invalid : 'Please enter a valid phone number.');
      }
    }).fail(function(){
      hideSending($w);
      addMsg($w, 'bot', (AVC.strings && AVC.strings.server_error) ? AVC.strings.server_error : 'Server error. Please try again.');
    });
  });

  // Chat input
  $(document).on('click', '.avc-send', function(){
    const $w = $(this).closest('.avc-widget');
    const $input = $w.find('.avc-text');
    const text = ($input.val() || '').trim();
    if(!text) return;

    addMsg($w, 'user', text);
    $input.val('');
    addMsg($w, 'bot', 'Thanks! For the fastest response, please use: About this vehicle, Get Details On WhatsApp, or Request Call Back.');
  });

  $(document).on('keydown', '.avc-text', function(e){
    if(e.key === 'Enter'){
      e.preventDefault();
      $(this).closest('.avc-widget').find('.avc-send').click();
    }
  });

});
