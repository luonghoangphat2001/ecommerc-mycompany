import { useState, useEffect, useRef } from 'react';
import { useNavigate } from 'react-router-dom';
import useCartStore from '../../cart/store/useCartStore';
import useSettingsStore from '../../../store/useSettingsStore';
import useUserAddress from '../../address/hooks/useUserAddress';
import orderService from '../../order/services/orderService';
import { clearIdempotencyKey, getIdempotencyKey } from '../services/idempotencyKey';
import { unwrapApiList, unwrapApiObject } from '../../../api/apiResponse';

const useCheckoutForm = (initialUser) => {
  const navigate = useNavigate();
  const { items, summary, clearCart } = useCartStore();
  const translate = useSettingsStore((state) => state.translate);
  const { getShippingFormData, getBillingFormData } = useUserAddress();
  const [shippingMethods, setShippingMethods] = useState([]);

  const [formData, setFormData] = useState({
    firstName: '',
    lastName: '',
    email: '',
    phone: '',
    address: '',
    city: '',
    country: 'VN',
    state: '',
    region: '',
    subRegion: '',
    note: '',
    paymentMethod: 'cod',
    shippingMethod: 'flat_rate',
    billingSameAsShipping: true,
    billingFirstName: '',
    billingLastName: '',
    billingPhone: '',
    billingEmail: '',
    billingAddress: '',
    billingCity: '',
    billingCountry: 'VN',
    billingState: '',
    billingRegion: '',
    billingSubRegion: ''
  });

  // Update form when user data changes (after API load)
  useEffect(() => {
    if (initialUser) {
      const shipping = getShippingFormData();
      const billing = getBillingFormData();

      setFormData(prev => ({
        ...prev,
        firstName: shipping.firstName || prev.firstName,
        lastName: shipping.lastName || prev.lastName,
        email: shipping.email || prev.email,
        phone: shipping.phone || prev.phone,
        address: shipping.address || prev.address,
        city: shipping.city || prev.city,
        country: shipping.country || prev.country,
        state: shipping.state || prev.state,
        region: shipping.region || prev.region,
        subRegion: shipping.subRegion || prev.subRegion,
        billingFirstName: billing.billingFirstName || prev.billingFirstName,
        billingLastName: billing.billingLastName || prev.billingLastName,
        billingPhone: billing.billingPhone || prev.billingPhone,
        billingEmail: billing.billingEmail || prev.billingEmail,
        billingAddress: billing.billingAddress || prev.billingAddress,
        billingCity: billing.billingCity || prev.billingCity,
        billingCountry: billing.billingCountry || prev.billingCountry,
        billingState: billing.billingState || prev.billingState,
        billingRegion: billing.billingRegion || prev.billingRegion,
        billingSubRegion: billing.billingSubRegion || prev.billingSubRegion,
        billingSameAsShipping: billing.billingSameAsShipping
      }));
    }
  }, [initialUser, getShippingFormData, getBillingFormData]);

  const lastSyncKeyRef = useRef('');

  // Fetch shipping methods and sync cart when address changes
  useEffect(() => {
    if (!items || items.length === 0 || !formData.country) {
      return;
    }

    const itemsKey = items.map((i) => `${i.id}-${i.quantity}`).join(',');
    const couponKey = summary?.coupon?.code || summary?.coupon_code || '';
    const currentSyncKey = `${formData.country}|${formData.state}|${formData.city}|${formData.shippingMethod}|${couponKey}|${itemsKey}`;

    if (lastSyncKeyRef.current === currentSyncKey) {
      return;
    }

    const fetchShipping = async () => {
      try {
        const { default: cartApi } = await import('../../cart/services/cartApi');
        const methodsRes = await cartApi.getShippingMethods(items, formData.country, formData.state);
        const methodsList = unwrapApiList(methodsRes, []);
        if (methodsList.length > 0) {
          setShippingMethods(methodsList);
          const hasCurrentMethod = methodsList.some(
            (m) => m.id === formData.shippingMethod || m.code === formData.shippingMethod || m.method_id === formData.shippingMethod
          );
          if (!hasCurrentMethod) {
            const firstId = methodsList[0].id ?? methodsList[0].method_id ?? methodsList[0].code ?? 'flat_rate';
            setFormData((prev) => ({ ...prev, shippingMethod: firstId }));
          }
        } else {
          setShippingMethods([]);
        }

        const payload = items.map((item) => ({
          product_id: item.id,
          quantity: item.quantity,
          variant_id: item.variant_id || null,
        }));

        const syncRes = await cartApi.syncCart({
          items: payload,
          shipping_method: formData.shippingMethod,
          country: formData.country,
          state: formData.state,
          coupon_code: couponKey || undefined,
        });

        lastSyncKeyRef.current = currentSyncKey;

        const syncedData = unwrapApiObject(syncRes);
        if (syncedData?.summary) {
          useCartStore.setState({ summary: syncedData.summary });
        }
      } catch (err) {
        console.error('Failed to fetch shipping/sync', err);
      }
    };

    const timeoutId = setTimeout(fetchShipping, 400);
    return () => clearTimeout(timeoutId);
  }, [
    formData.country,
    formData.state,
    formData.city,
    formData.shippingMethod,
    items,
    summary?.coupon?.code,
    summary?.coupon_code,
  ]);

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState(null);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (items.length === 0) {
      setError(translate('checkout.cart_empty_error'));
      return;
    }

    setIsSubmitting(true);
    setError(null);

    try {
      const orderData = {
        email: formData.email,
        phone: formData.phone,
        shipping_address: {
          first_name: formData.firstName,
          last_name: formData.lastName,
          phone: formData.phone,
          country: formData.country || 'VN',
          street: formData.address,
          city: formData.country?.toLowerCase() === 'vn' ? (formData.state || formData.city || 'Vietnam') : formData.city,
          state: formData.state,
          region: formData.region,
          sub_region: formData.subRegion,
          address_line_2: formData.subRegion,
          email: formData.email,
        },
        billing_address: formData.billingSameAsShipping ? undefined : {
          first_name: formData.billingFirstName,
          last_name: formData.billingLastName,
          phone: formData.billingPhone,
          email: formData.billingEmail,
          country: formData.billingCountry || 'VN',
          street: formData.billingAddress,
          city: formData.billingCountry?.toLowerCase() === 'vn' ? (formData.billingState || formData.billingCity || 'Vietnam') : formData.billingCity,
          state: formData.billingState,
          region: formData.billingRegion,
          sub_region: formData.billingSubRegion,
          address_line_2: formData.billingSubRegion,
        },
        items: items.map(item => ({
          product_id: item.id,
          variant_id: item.variant_id || null,
          qty: item.quantity,
          price: item.effective_price ?? item.price
        })),
        shipping_method: formData.shippingMethod || 'flat_rate',
        payment_method: formData.paymentMethod || 'cod',
        notes: formData.note,
        coupon_code: summary?.coupon?.code || summary?.coupon_code || undefined,
        shipping_fee: summary?.shipping?.amount ?? summary?.shipping_cost ?? 0,
        tax_amount: summary?.tax?.amount ?? summary?.tax_amount ?? 0,
        discount_amount: summary?.discount?.amount ?? summary?.discount_amount ?? 0,
        grand_total: summary?.total || 0,
      };

      const response = await orderService.create(orderData, getIdempotencyKey(orderData));
      const order = unwrapApiObject(response);

      clearIdempotencyKey();
      clearCart();
      navigate('/checkout/success', { state: { order } });
    } catch (err) {
      console.error('Checkout error:', err);
      // The API puts the messages of a 422 response in `data`, keyed by field.
      const validationErrors = err.response?.status === 422 ? err.response.data?.data : null;
      const firstErrorMessage = validationErrors ? Object.values(validationErrors).flat()[0] : null;
      setError(firstErrorMessage || err.response?.data?.message || translate('checkout.generic_error'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleInputChange = (e) => {
    const { name, value, type } = e.target;
    if (type === 'number') {
      setFormData(prev => ({ ...prev, [name]: value === '' ? '' : parseFloat(value) }));
    } else {
      setFormData(prev => ({ ...prev, [name]: value }));
    }
  };

  const handlePaymentChange = (e) => {
    setFormData(prev => ({ ...prev, paymentMethod: e.target.value }));
  };

  const handleShippingChange = (e) => {
    setFormData(prev => ({ ...prev, shippingMethod: e.target.value }));
  };

  const handleBillingToggle = (e) => {
    const checked = e.target.checked;
    setFormData(prev => {
      const newState = { ...prev, billingSameAsShipping: checked };
      if (checked) {
        newState.billingFirstName = prev.firstName;
        newState.billingLastName = prev.lastName;
        newState.billingPhone = prev.phone;
        newState.billingEmail = prev.email;
        newState.billingAddress = prev.address;
        newState.billingCity = prev.city;
        newState.billingCountry = prev.country;
        newState.billingState = prev.state;
        newState.billingRegion = prev.region;
        newState.billingSubRegion = prev.subRegion;
      }
      return newState;
    });
  };

  return {
    formData,
    shippingMethods,
    isSubmitting,
    error,
    handleSubmit,
    handleInputChange,
    handlePaymentChange,
    handleShippingChange,
    handleBillingToggle
  };
};

export default useCheckoutForm;
