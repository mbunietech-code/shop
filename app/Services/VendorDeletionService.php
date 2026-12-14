<?php

namespace App\Services;

use App\Models\Banner;
use App\Models\Cart;
use App\Models\CategoryShippingCost;
use App\Models\Chatting;
use App\Models\Coupon;
use App\Models\DealOfTheDay;
use App\Models\DeliveryMan;
use App\Models\FlashDealProduct;
use App\Models\Order;
use App\Models\OrderTransaction;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\SellerWallet;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\Shop;
use App\Models\ShopFollower;
use App\Models\Translation;
use App\Models\Wishlist;
use App\Models\WithdrawRequest;
use App\Traits\FileManagerTrait;
use Illuminate\Support\Facades\DB;

/**
 * Permanently removes a vendor. Only vendors without any order or money history
 * may be removed, so order and finance reports never point at a missing vendor.
 * Vendors with history must be suspended instead.
 */
class VendorDeletionService
{
    use FileManagerTrait;

    private const WALLET_FIELDS = [
        'total_earning', 'withdrawn', 'commission_given', 'pending_withdraw',
        'delivery_charge_earned', 'collected_cash', 'total_tax_collected',
    ];

    /**
     * @return string|null translation key explaining why the vendor cannot be deleted, null when it can.
     */
    public function getBlocker(int $vendorId): ?string
    {
        if (Order::where(['seller_is' => 'seller', 'seller_id' => $vendorId])->exists()) {
            return 'vendor_has_orders_please_suspend_instead';
        }
        if (OrderTransaction::where(['seller_is' => 'seller', 'seller_id' => $vendorId])->exists()) {
            return 'vendor_has_transactions_please_suspend_instead';
        }
        if (WithdrawRequest::where('seller_id', $vendorId)->exists()) {
            return 'vendor_has_withdraw_requests_please_suspend_instead';
        }
        foreach (SellerWallet::where('seller_id', $vendorId)->get() as $wallet) {
            foreach (self::WALLET_FIELDS as $field) {
                if (abs((float)$wallet->{$field}) > 0.001) {
                    return 'vendor_wallet_is_not_empty_please_suspend_instead';
                }
            }
        }
        return null;
    }

    public function deleteVendor(Seller $vendor): void
    {
        $files = [];

        DB::transaction(function () use ($vendor, &$files) {
            $products = Product::where(['added_by' => 'seller', 'user_id' => $vendor->id])->get();
            $productIds = $products->pluck('id')->all();
            foreach ($products as $product) {
                foreach (json_decode($product['images'] ?? '[]', true) ?: [] as $image) {
                    $files[] = '/product/' . (is_array($image) ? ($image['image_name'] ?? '') : $image);
                }
                $files[] = '/product/thumbnail/' . $product['thumbnail'];
            }

            Translation::where('translationable_type', 'App\Models\Product')->whereIn('translationable_id', $productIds)->delete();
            Cart::whereIn('product_id', $productIds)->delete();
            Wishlist::whereIn('product_id', $productIds)->delete();
            FlashDealProduct::whereIn('product_id', $productIds)->delete();
            DealOfTheDay::whereIn('product_id', $productIds)->delete();
            Review::whereIn('product_id', $productIds)->delete();
            Banner::where('resource_type', 'product')->whereIn('resource_id', $productIds)->update(['published' => 0, 'resource_id' => null]);
            Product::whereIn('id', $productIds)->delete();

            foreach (Shop::where('seller_id', $vendor->id)->get() as $shop) {
                $files[] = '/shop/' . $shop['image'];
                foreach (['banner', 'bottom_banner', 'offer_banner'] as $field) {
                    $files[] = '/shop/banner/' . $shop[$field];
                }
                ShopFollower::where('shop_id', $shop->id)->delete();
                Banner::where(['resource_type' => 'shop', 'resource_id' => $shop->id])->update(['published' => 0, 'resource_id' => null]);
                $shop->delete();
            }

            Coupon::where(['coupon_bearer' => 'seller', 'seller_id' => $vendor->id])->delete();
            ShippingMethod::where(['creator_type' => 'seller', 'creator_id' => $vendor->id])->delete();
            CategoryShippingCost::where('seller_id', $vendor->id)->delete();
            ShippingType::where('seller_id', $vendor->id)->delete();
            Chatting::where('seller_id', $vendor->id)->delete();
            DeliveryMan::where('seller_id', $vendor->id)->update(['is_active' => 0, 'auth_token' => null]);
            SellerWallet::where('seller_id', $vendor->id)->delete();

            $files[] = '/seller/' . $vendor['image'];
            $vendor->delete();
        });

        // Files are removed only after the database changes are committed.
        foreach ($files as $file) {
            if (!str_ends_with($file, '/') && !str_ends_with($file, '/def.png')) {
                $this->delete(filePath: $file);
            }
        }

        cacheRemoveByType(type: 'products');
        cacheRemoveByType(type: 'shops');
        cacheRemoveByType(type: 'sellers');
    }
}
