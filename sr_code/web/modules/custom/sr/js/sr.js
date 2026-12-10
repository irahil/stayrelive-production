jQuery(document).ready(function ($) {

  jQuery(".view-hero-slider video").attr('playsinline', 'playsinline');
  

  // Function to set the showMonths option based on screen size
  function setFlatpickrOptions() {
      const windowWidth = $(window).width();
      const isMdScreen = windowWidth >= 768;

      const flatpickrOptions = {
        altInput: true,
        mode: "range",
        minDate: "today",
        altFormat: "J M y",
        dateFormat: "Y-m-d"
      };

      if (isMdScreen) {
          flatpickrOptions.showMonths = 2;
      } else {
          flatpickrOptions.showMonths = 1;
      }

      flatpickr('#flatpickr_date_range', flatpickrOptions);

      const datepickerElements = document.querySelectorAll(".flatpickr_date_range_nav");
      datepickerElements.forEach((element) => {
        const flatpickrInstance = flatpickr(element, flatpickrOptions);
        flatpickrInstance.set("showMonths", isMdScreen ? 2 : 1);
      });
  }

  setFlatpickrOptions();

  $(window).on('resize', function () {
      setFlatpickrOptions();
  });
});

function customReset() {
  document.getElementById('edit-price-min').value = '';
  document.getElementById('edit-price-max').value = '';
  ['slider-1', 'slider-2'].forEach(function (id, i) {
    var slider = document.getElementById(id);
    if (slider) {
      slider.value = i === 0 ? slider.min : slider.max;
      slider.dispatchEvent(new Event('input'));
    }
  });
  document.getElementById('edit-price-min').value = '';
  document.getElementById('edit-price-max').value = '';

  var uncheck=document.getElementsByTagName('input');
  for(var i=0;i<uncheck.length;i++) {
   if(uncheck[i].type=='checkbox' && uncheck[i].name.startsWith("amenities")) {
    uncheck[i].checked=false;
   }
  }
  return false;
}

// function initFlatpickr() {
//   const isMobile = window.innerWidth <= 758;

//   const datepickerElements = document.querySelectorAll(".flatpickr_date_range_nav");
//   const flatpickr_date_range = document.getElementById('flatpickr_date_range');


//   datepickerElements.forEach((element) => {
//     const flatpickrInstance = flatpickr(element, {
//       mode:"range",
//       minDate: "today"
//     });

//     flatpickrInstance.set("showMonths", isMobile ? 1 : 2);
//   });


//   const flatpickrInstance2 = flatpickr(flatpickr_date_range, {
//     mode:"range",
//     minDate: "today"
//   });

//   flatpickrInstance2.set("showMonths", isMobile ? 1 : 2);
// }

// Price range slider in the search filter panel. Its bounds come from the
// current results (PropertySearchForm::priceSlider()); moving it fills the
// minimum and maximum price fields, which stay empty until then so an
// untouched slider never filters the results.
document.addEventListener('DOMContentLoaded', function () {
  var sliderOne = document.getElementById('slider-1');
  var sliderTwo = document.getElementById('slider-2');
  if (!sliderOne || !sliderTwo) {
    return;
  }
  var sliderTrack = document.querySelector('.slider-track');
  var labelOne = document.getElementById('slider-1-value');
  var labelTwo = document.getElementById('slider-2-value');
  var min = parseInt(sliderOne.min, 10);
  var max = parseInt(sliderOne.max, 10);

  function percent(value) {
    return max > min ? ((value - min) / (max - min)) * 100 : 0;
  }

  function fillColor() {
    var p1 = percent(parseInt(sliderOne.value, 10));
    var p2 = percent(parseInt(sliderTwo.value, 10));
    if (sliderTrack) {
      sliderTrack.style.background = 'linear-gradient(to right, #dadae5 ' + p1 + '%, #0B8D9F ' + p1 + '%, #0B8D9F ' + p2 + '%, #dadae5 ' + p2 + '%)';
    }
    if (labelOne) { labelOne.textContent = sliderOne.value; }
    if (labelTwo) { labelTwo.textContent = sliderTwo.value; }
  }

  function moved(event) {
    if (parseInt(sliderTwo.value, 10) < parseInt(sliderOne.value, 10)) {
      if (event.target === sliderOne) {
        sliderOne.value = sliderTwo.value;
      }
      else {
        sliderTwo.value = sliderOne.value;
      }
    }
    fillColor();
    jQuery('#edit-price-min').val(sliderOne.value);
    jQuery('#edit-price-max').val(sliderTwo.value);
  }

  ['input', 'change'].forEach(function (type) {
    sliderOne.addEventListener(type, moved);
    sliderTwo.addEventListener(type, moved);
  });

  // Typing in the price fields moves the slider to match.
  jQuery('#edit-price-min, #edit-price-max').on('input', function () {
    var low = parseInt(jQuery('#edit-price-min').val(), 10);
    var high = parseInt(jQuery('#edit-price-max').val(), 10);
    sliderOne.value = isNaN(low) ? min : low;
    sliderTwo.value = isNaN(high) ? max : high;
    fillColor();
  });

  fillColor();
});

jQuery(document).ready(function () {
  function hideMessages(){
    var isLoginMessage = jQuery('.messages-list');
      if (isLoginMessage.length) {
        setTimeout(function () {
          isLoginMessage.fadeOut('slow');
      }, 3000);
    }
  }
  // On page load
  hideMessages();

  // On ajax request
  jQuery(document).ajaxComplete(function () {
    hideMessages();
  });
});

jQuery(document).ready(function () {
  function toggleClearButton(inputField, checkDefaultValue = false) {
      let clearButton = jQuery(inputField).siblings(".clear-search");
      let value = jQuery(inputField).val().trim();

      // Apply default value check only for .search-city-default-check
      if (checkDefaultValue && (value === "" || jQuery(inputField).is(":hidden"))) {
          clearButton.hide();
      } else if (!checkDefaultValue && value === "") {
          clearButton.hide();
      } else {
          clearButton.show();
      }
  }

  // Add clear button dynamically where necessary (City & Date fields)
  jQuery(".search-city input, .search-date input").each(function () {
      if (jQuery(this).siblings(".clear-search").length === 0) {
          jQuery(this).after('<button type="button" class="clear-search">✖</button>');
      }
      // Check for default value only if it's inside .search-city-default-check
      let checkDefaultValue = jQuery(this).closest(".search-city-default-check").length > 0;
      toggleClearButton(this, checkDefaultValue);
  });

  // Show/hide clear button when typing (City & Date fields)
  jQuery(".search-city input, .search-date input").on("input", function () {
      let checkDefaultValue = jQuery(this).closest(".search-city-default-check").length > 0;
      toggleClearButton(this, checkDefaultValue);
  });

  // Clear field when clicking the button (City & Date fields)
  jQuery(".search-city, .search-date").on("click", ".clear-search", function () {
      let inputField = jQuery(this).siblings("input");
      inputField.val("").trigger("input");
      jQuery(this).hide(); // Hide clear button after clearing field
  });
});

// Auto-submit-on-date-selected (Drupal.behaviors.autoSubmitPriceForm) was
// removed entirely — it fired on every form sharing the 'flatpickr_date_range'
// id (HomeSearchForm, PropertySearchForm/listing, PriceForm/property detail,
// BookingEditForm), submitting the instant a date range was picked before
// the guest had finished choosing a city or clicked Search. Confirmed
// unwanted on the homepage, the listing page, and the property detail page —
// nothing asked to keep it, so it's gone rather than re-scoped again.